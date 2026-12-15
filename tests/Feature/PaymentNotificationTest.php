<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Showtime;
use App\Models\User;
use App\Payments\VerifiedGatewayNotification;
use App\Services\BookingHoldService;
use App\Services\PaymentAttemptService;
use App\Services\PaymentNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function attempt()
    {
        $user = User::factory()->create();
        $cinema = Cinema::create(['name' => 'QA '.(Cinema::count() + 1), 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 1]);
        $movie = Movie::create(['title' => 'QA', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 100000, 'status' => 'active']);

        $hold = app(BookingHoldService::class)->start($user->id, $showtime->id, collect(['A1']));

        return app(PaymentAttemptService::class)->open($user, $hold, 100000, [], null);
    }

    private function notice(string $reference, bool $successful = true,
        string $transactionId = '123456789', int $amount = 100000,
        string $currency = 'VND'): VerifiedGatewayNotification
    {
        return new VerifiedGatewayNotification($reference, $transactionId, $amount,
            $currency, $successful, $successful ? '00' : '24', $successful ? '00' : '02');
    }

    public function test_success_is_verified_once_without_issuing_order_or_ticket(): void
    {
        $attempt = $this->attempt();
        $service = app(PaymentNotificationService::class);
        $first = $service->record($this->notice($attempt->reference));
        $second = $service->record($this->notice($attempt->reference));

        $this->assertSame('verified', $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('123456789', $first->provider_transaction_id);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_locked_notification_outcome_distinguishes_first_capture_from_duplicate(): void
    {
        $attempt = $this->attempt();
        $service = app(PaymentNotificationService::class);

        $first = $service->recordWithOutcome($this->notice($attempt->reference));
        $duplicate = $service->recordWithOutcome($this->notice($attempt->reference));

        $this->assertFalse($first['already_recorded']);
        $this->assertTrue($duplicate['already_recorded']);
        $this->assertSame($first['attempt']->id, $duplicate['attempt']->id);
        $this->assertSame('verified', $attempt->fresh()->status);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_signed_amount_currency_and_reference_must_match_attempt(): void
    {
        $attempt = $this->attempt();
        $service = app(PaymentNotificationService::class);
        foreach ([
            $this->notice($attempt->reference, amount: 99999),
            $this->notice($attempt->reference, currency: 'USD'),
            $this->notice('TDUNKNOWN'),
        ] as $notice) {
            try {
                $service->record($notice);
                $this->fail('Mismatched notification was accepted.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('pending', $attempt->fresh()->status);
    }

    public function test_success_after_expiry_is_marked_for_refund_without_ticket(): void
    {
        $attempt = $this->attempt();
        $attempt->update(['expires_at' => now()->subSecond()]);
        $result = app(PaymentNotificationService::class)->record($this->notice($attempt->reference));

        $this->assertSame('refund_required', $result->status);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_success_for_superseded_attempt_requires_refund(): void
    {
        $attempt = $this->attempt();
        $attempt->update(['status' => 'superseded']);
        $result = app(PaymentNotificationService::class)->record($this->notice($attempt->reference));

        $this->assertSame('refund_required', $result->status);
    }

    public function test_failure_is_recorded_without_payment(): void
    {
        $attempt = $this->attempt();
        $result = app(PaymentNotificationService::class)->record($this->notice($attempt->reference, false));
        $this->assertSame('failed', $result->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_late_success_after_failure_records_a_refund_obligation(): void
    {
        $attempt = $this->attempt();
        $service = app(PaymentNotificationService::class);
        $service->record($this->notice($attempt->reference, false));

        $late = $service->record($this->notice($attempt->reference, true, '987654321'));

        $this->assertSame('refund_required', $late->status);
        $this->assertSame('987654321', $late->provider_transaction_id);
        $this->assertStringContainsString('123456789', $late->resolution_reason);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_conflicting_second_transaction_is_rejected(): void
    {
        $attempt = $this->attempt();
        $service = app(PaymentNotificationService::class);
        $service->record($this->notice($attempt->reference));
        $this->expectException(ValidationException::class);
        $service->record($this->notice($attempt->reference, transactionId: '987654321'));
    }

    public function test_provider_transaction_cannot_be_reused_for_another_attempt(): void
    {
        $first = $this->attempt();
        $second = $this->attempt();
        $service = app(PaymentNotificationService::class);
        $service->record($this->notice($first->reference));

        $this->expectException(ValidationException::class);
        $service->record($this->notice($second->reference));
    }
}
