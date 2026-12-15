<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\User;
use App\Payments\VerifiedGatewayNotification;
use App\Services\BookingHoldService;
use App\Services\PaymentAttemptService;
use App\Services\PaymentNotificationService;
use App\Services\VerifiedPaymentFinalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VerifiedPaymentFinalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function attempt()
    {
        $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'Verified QA', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 1]);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1,
            'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
        $movie = Movie::create(['title' => 'Verified QA', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 100000, 'status' => 'active']);
        $food = FoodItem::create(['name' => 'QA Bắp', 'price' => 20000, 'status' => 'available']);
        $this->actingAs($user);
        $hold = app(BookingHoldService::class)->start($user->id, $showtime->id, collect(['A1']));
        session()->forget('booking.hold');

        return app(PaymentAttemptService::class)->open($user, $hold, 120000,
            [$food->id => ['quantity' => 1, 'price' => '20000.00']], null);
    }

    private function markVerified($attempt): void
    {
        app(PaymentNotificationService::class)->record(new VerifiedGatewayNotification(
            $attempt->reference, '123456789', 120000, 'VND', true, '00', '00'));
    }

    private function signedIpn($attempt, array $changes = []): array
    {
        config()->set('payments.vnpay.merchant_code', 'TESTCODE');
        config()->set('payments.vnpay.hash_secret', 'qa-only-vnpay-ipn-secret');
        $fields = array_replace([
            'vnp_TmnCode' => 'TESTCODE', 'vnp_Amount' => '12000000',
            'vnp_CurrCode' => 'VND', 'vnp_TxnRef' => $attempt->reference,
            'vnp_TransactionNo' => '123456789', 'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'Thanh toan ve',
        ], $changes);
        ksort($fields);
        $fields['vnp_SecureHash'] = hash_hmac('sha512',
            http_build_query($fields, '', '&', PHP_QUERY_RFC1738), 'qa-only-vnpay-ipn-secret');

        return $fields;
    }

    public function test_verified_attempt_finalizes_once_and_links_original_attempt(): void
    {
        $attempt = $this->attempt();
        $this->markVerified($attempt);
        $service = app(VerifiedPaymentFinalizationService::class);
        $first = $service->finalize($attempt->id);
        $second = $service->finalize($attempt->id);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('finalized', $attempt->fresh()->status);
        $this->assertSame($first->id, $attempt->fresh()->order_id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_unverified_attempt_cannot_finalize(): void
    {
        $attempt = $this->attempt();
        $this->expectException(ValidationException::class);
        try {
            app(VerifiedPaymentFinalizationService::class)->finalize($attempt->id);
        } finally {
            $this->assertDatabaseCount('orders', 0);
        }
    }

    public function test_price_change_after_capture_marks_refund_required_with_reason(): void
    {
        $attempt = $this->attempt();
        $this->markVerified($attempt);
        FoodItem::firstOrFail()->update(['price' => 30000]);

        $result = app(VerifiedPaymentFinalizationService::class)->finalize($attempt->id);

        $this->assertNull($result);
        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertNotEmpty($attempt->fresh()->resolution_reason);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_deleted_customer_after_capture_is_marked_for_refund(): void
    {
        $attempt = $this->attempt();
        $this->markVerified($attempt);
        $attempt->user->delete();

        $result = app(VerifiedPaymentFinalizationService::class)->finalize($attempt->id);

        $this->assertNull($result);
        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_signed_ipn_finalizes_once_and_duplicate_reports_already_confirmed(): void
    {
        $attempt = $this->attempt();
        $payload = $this->signedIpn($attempt);

        $this->getJson(route('booking.payment.vnpay.ipn', $payload))
            ->assertOk()->assertJsonPath('RspCode', '00');
        $this->getJson(route('booking.payment.vnpay.ipn', $payload))
            ->assertOk()->assertJsonPath('RspCode', '02');
        $this->assertSame('finalized', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_signed_late_success_after_failed_ipn_requires_refund(): void
    {
        $attempt = $this->attempt();
        $this->getJson(route('booking.payment.vnpay.ipn', $this->signedIpn($attempt, [
            'vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02',
        ])))->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('failed', $attempt->fresh()->status);

        $this->getJson(route('booking.payment.vnpay.ipn', $this->signedIpn($attempt, [
            'vnp_TransactionNo' => '987654321',
        ])))->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_signed_suspected_fraud_charge_is_held_for_manual_reconciliation(): void
    {
        $attempt = $this->attempt();
        $this->getJson(route('booking.payment.vnpay.ipn', $this->signedIpn($attempt, [
            'vnp_ResponseCode' => '07', 'vnp_TransactionStatus' => '07',
        ])))->assertOk()->assertJsonPath('RspCode', '00');

        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertStringContainsString('gian lận', $attempt->fresh()->resolution_reason);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_suspected_charge_without_provider_id_can_be_enriched_by_a_later_signed_notice(): void
    {
        $attempt = $this->attempt();
        $withoutId = $this->signedIpn($attempt, [
            'vnp_ResponseCode' => '07', 'vnp_TransactionStatus' => '07',
        ]);
        unset($withoutId['vnp_TransactionNo'], $withoutId['vnp_SecureHash']);
        ksort($withoutId);
        $withoutId['vnp_SecureHash'] = hash_hmac('sha512',
            http_build_query($withoutId, '', '&', PHP_QUERY_RFC1738), 'qa-only-vnpay-ipn-secret');
        $this->getJson(route('booking.payment.vnpay.ipn', $withoutId))
            ->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->provider_transaction_id);

        $withId = $this->signedIpn($attempt, [
            'vnp_ResponseCode' => '07', 'vnp_TransactionStatus' => '07',
        ]);
        $this->getJson(route('booking.payment.vnpay.ipn', $withId))
            ->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('123456789', $attempt->fresh()->provider_transaction_id);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_ipn_rejects_tampered_signature_and_signed_amount_mismatch_without_ticket(): void
    {
        $attempt = $this->attempt();
        $tampered = $this->signedIpn($attempt);
        $tampered['vnp_Amount'] = '13000000';
        $this->getJson(route('booking.payment.vnpay.ipn', $tampered))
            ->assertOk()->assertJsonPath('RspCode', '97');

        $wrongAmount = $this->signedIpn($attempt, ['vnp_Amount' => '13000000']);
        $this->getJson(route('booking.payment.vnpay.ipn', $wrongAmount))
            ->assertOk()->assertJsonPath('RspCode', '04');
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_signed_ipn_after_hold_expiry_records_refund_obligation(): void
    {
        $attempt = $this->attempt();
        $attempt->update(['expires_at' => now()->subSecond()]);
        $this->getJson(route('booking.payment.vnpay.ipn', $this->signedIpn($attempt)))
            ->assertOk()->assertJsonPath('RspCode', '00');

        $this->assertSame('refund_required', $attempt->fresh()->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_ipn_without_merchant_configuration_fails_closed(): void
    {
        config()->set('payments.vnpay.merchant_code', null);
        config()->set('payments.vnpay.hash_secret', null);
        $this->getJson(route('booking.payment.vnpay.ipn'))
            ->assertStatus(503)->assertJsonPath('RspCode', '99');
        $this->assertDatabaseCount('orders', 0);
    }
}
