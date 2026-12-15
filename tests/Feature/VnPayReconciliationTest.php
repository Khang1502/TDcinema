<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\PaymentAttempt;
use App\Models\Room;
use App\Models\Showtime;
use App\Models\User;
use App\Services\VnPayReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VnPayReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const QUERY_URL = 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction';

    private const SECRET = 'qa-only-reconciliation-secret';

    private const HASH_FIELDS = [
        'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message',
        'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount', 'vnp_BankCode',
        'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType',
        'vnp_TransactionStatus', 'vnp_OrderInfo', 'vnp_PromotionCode',
        'vnp_PromotionAmount',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('payments.vnpay.merchant_code', 'TESTCODE');
        config()->set('payments.vnpay.hash_secret', self::SECRET);
        config()->set('payments.vnpay.query_url', self::QUERY_URL);
        config()->set('payments.vnpay.query_ip', '127.0.0.1');
    }

    private function attempt(): PaymentAttempt
    {
        $user = User::factory()->create();
        $cinema = Cinema::create(['name' => 'Reconcile QA', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 1]);
        $movie = Movie::create(['title' => 'Reconcile QA', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 120000, 'status' => 'active']);

        return PaymentAttempt::create([
            'reference' => 'TDRECON1', 'idempotency_key' => 'reconcile-qa-1',
            'user_id' => $user->id, 'showtime_id' => $showtime->id,
            'method' => 'vnpay', 'hold_token' => 'qa-hold',
            'seat_codes' => ['A1'], 'combo_items' => [],
            'amount_vnd' => 120000, 'currency' => 'VND', 'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function signedResponse(string $reference, array $changes = []): array
    {
        $fields = array_replace([
            'vnp_ResponseId' => 'RESP1', 'vnp_Command' => 'querydr',
            'vnp_ResponseCode' => '00', 'vnp_Message' => 'Success',
            'vnp_TmnCode' => 'TESTCODE', 'vnp_TxnRef' => $reference,
            'vnp_Amount' => '12000000', 'vnp_BankCode' => 'NCB',
            'vnp_PayDate' => '20261206100500', 'vnp_TransactionNo' => '123456789',
            'vnp_TransactionType' => '01', 'vnp_TransactionStatus' => '01',
            'vnp_OrderInfo' => 'Thanh toan ve',
        ], $changes);
        $data = implode('|', array_map(fn ($key) => (string) ($fields[$key] ?? ''), self::HASH_FIELDS));
        $fields['vnp_SecureHash'] = hash_hmac('sha512', $data, self::SECRET);

        return $fields;
    }

    public function test_pending_result_is_rate_limited_and_never_issues_ticket(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference), 200)]);
        $service = app(VnPayReconciliationService::class);

        $this->assertSame('not_due', $service->reconcile($attempt->id));
        $this->travel(3)->minutes();
        $this->assertSame('pending', $service->reconcile($attempt->id));
        $this->assertSame('not_due', $service->reconcile($attempt->id));
        $this->assertSame(1, $attempt->fresh()->query_attempts);
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
        Http::assertSentCount(1);
    }

    public function test_signed_success_after_hold_expiry_records_refund_obligation(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference,
            ['vnp_TransactionStatus' => '00']), 200)]);
        $this->travel(11)->minutes();

        $this->assertSame('refund_required', app(VnPayReconciliationService::class)->reconcile($attempt->id));
        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertSame('123456789', $attempt->fresh()->provider_transaction_id);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_failed_attempt_is_requeried_for_a_late_provider_charge(): void
    {
        $attempt = $this->attempt();
        $attempt->update(['status' => 'failed', 'provider_transaction_id' => '111111111',
            'resolved_at' => now()]);
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference,
            ['vnp_TransactionStatus' => '00']), 200)]);
        $this->travel(3)->minutes();

        $this->artisan('cinema:reconcile-vnpay')
            ->expectsOutput('Giao dịch đến hạn: 1')->assertExitCode(0);
        $this->artisan('cinema:reconcile-vnpay', ['--run' => true])
            ->assertExitCode(0);

        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertSame('123456789', $attempt->fresh()->provider_transaction_id);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_querydr_suspected_fraud_charge_requires_manual_reconciliation(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference,
            ['vnp_TransactionStatus' => '07']), 200)]);
        $this->travel(3)->minutes();

        $this->assertSame('refund_required', app(VnPayReconciliationService::class)->reconcile($attempt->id));
        $this->assertStringContainsString('gian lận', $attempt->fresh()->resolution_reason);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_suspected_charge_without_provider_id_is_queried_again_for_evidence(): void
    {
        $attempt = $this->attempt();
        $attempt->update([
            'status' => 'refund_required',
            'resolution_reason' => 'Cổng báo đã trừ tiền nhưng nghi ngờ gian lận.',
            'resolved_at' => now(),
        ]);
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference,
            ['vnp_TransactionStatus' => '07']), 200)]);
        $this->travel(3)->minutes();

        $this->artisan('cinema:reconcile-vnpay')
            ->expectsOutput('Giao dịch đến hạn: 1')->assertExitCode(0);
        $this->artisan('cinema:reconcile-vnpay', ['--run' => true])->assertExitCode(0);

        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertSame('123456789', $attempt->fresh()->provider_transaction_id);
        $this->assertSame(1, $attempt->fresh()->query_attempts);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_invalid_query_signature_keeps_attempt_unpaid_and_records_one_try(): void
    {
        $attempt = $this->attempt();
        $bad = $this->signedResponse($attempt->reference);
        $bad['vnp_Amount'] = '99999900';
        Http::fake([self::QUERY_URL => Http::response($bad, 200)]);
        $this->travel(3)->minutes();

        $this->expectException(\InvalidArgumentException::class);
        try {
            app(VnPayReconciliationService::class)->reconcile($attempt->id);
        } finally {
            $this->assertSame('pending', $attempt->fresh()->status);
            $this->assertSame(1, $attempt->fresh()->query_attempts);
            $this->assertDatabaseCount('tickets', 0);
        }
    }

    public function test_missing_merchant_configuration_does_not_claim_a_query_slot(): void
    {
        $attempt = $this->attempt();
        config()->set('payments.vnpay.hash_secret', null);
        $this->travel(3)->minutes();

        $this->expectException(\InvalidArgumentException::class);
        try {
            app(VnPayReconciliationService::class)->reconcile($attempt->id);
        } finally {
            $this->assertSame(0, $attempt->fresh()->query_attempts);
            Http::assertNothingSent();
        }
    }

    public function test_three_uncertain_queries_stop_automatic_retries_for_manual_review(): void
    {
        $attempt = $this->attempt();
        $response = $this->signedResponse($attempt->reference,
            ['vnp_ResponseCode' => '91', 'vnp_TransactionStatus' => '',
                'vnp_TransactionNo' => '', 'vnp_Amount' => '']);
        Http::fakeSequence()->push($response, 200)->push($response, 200)->push($response, 200);
        $service = app(VnPayReconciliationService::class);

        $this->travel(3)->minutes();
        $this->assertSame('unknown', $service->reconcile($attempt->id));
        $this->travel(5)->minutes();
        $this->assertSame('unknown', $service->reconcile($attempt->id));
        $this->travel(15)->minutes();
        $this->assertSame('unknown', $service->reconcile($attempt->id));
        $this->assertSame('manual_review', $service->reconcile($attempt->id));

        $this->assertSame(3, $attempt->fresh()->query_attempts);
        $this->assertSame('91', $attempt->fresh()->last_query_response_code);
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
        Http::assertSentCount(3);
        $this->artisan('cinema:reconcile-vnpay')
            ->expectsOutput('Cần đối soát thủ công: 1; cần xử lý hoàn: 0')
            ->assertExitCode(0);
    }

    public function test_reconciliation_command_is_read_only_by_default_and_run_is_bounded(): void
    {
        $attempt = $this->attempt();
        $this->travel(3)->minutes();
        Http::fake([self::QUERY_URL => Http::response($this->signedResponse($attempt->reference), 200)]);

        $this->artisan('cinema:reconcile-vnpay')->assertExitCode(0);
        $this->assertSame(0, $attempt->fresh()->query_attempts);
        Http::assertNothingSent();

        $this->artisan('cinema:reconcile-vnpay', ['--run' => true, '--limit' => '1'])->assertExitCode(0);
        $this->assertSame(1, $attempt->fresh()->query_attempts);
        Http::assertSentCount(1);
    }
}
