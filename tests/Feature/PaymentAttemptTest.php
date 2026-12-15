<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Showtime;
use App\Models\User;
use App\Models\PaymentMethod;
use App\Services\PaymentAttemptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentAttemptTest extends TestCase
{
    use RefreshDatabase;

    private function showtime(): Showtime
    {
        $cinema = Cinema::create(['name' => 'TD QA', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 2]);
        $movie = Movie::create(['title' => 'QA', 'duration' => 90, 'status' => 'now_showing']);

        return Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 50000, 'status' => 'active']);
    }

    private function hold(User $user, Showtime $showtime): array
    {
        $hold = ['user_id' => $user->id, 'showtime_id' => $showtime->id,
            'token' => 'qa-hold-123', 'seats' => ['A2', 'A1'],
            'expires_at' => now()->addMinutes(8)->timestamp];
        foreach ($hold['seats'] as $code) {
            Cache::put("booking-hold:{$showtime->id}:{$code}", $hold,
                now()->setTimestamp($hold['expires_at']));
        }

        return $hold;
    }

    public function test_same_quote_retry_returns_one_immutable_pending_attempt(): void
    {
        $user = User::factory()->create();
        $showtime = $this->showtime();
        $hold = $this->hold($user, $showtime);
        $service = app(PaymentAttemptService::class);
        $first = $service->open($user, $hold, 120000, [5 => ['quantity' => 2, 'price' => '10000.00']], 'QA20');
        $second = $service->open($user, $hold, 120000, [5 => ['quantity' => 2, 'price' => '10000.00']], 'QA20');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('pending', $first->status);
        $this->assertSame('VND', $first->currency);
        $this->assertSame(['A1', 'A2'], $first->seat_codes);
        $this->assertSame(120000, $first->amount_vnd);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_changed_quote_supersedes_old_pending_attempt(): void
    {
        $user = User::factory()->create();
        $showtime = $this->showtime();
        $hold = $this->hold($user, $showtime);
        $service = app(PaymentAttemptService::class);
        $first = $service->open($user, $hold, 120000, [], null);
        $second = $service->open($user, $hold, 100000, [], 'QA20');

        $this->assertNotSame($first->reference, $second->reference);
        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertSame('pending', $second->status);
        $this->assertDatabaseCount('payment_attempts', 2);
    }

    public function test_verified_charge_blocks_a_second_attempt_for_the_same_hold(): void
    {
        $user = User::factory()->create();
        $hold = $this->hold($user, $this->showtime());
        $service = app(PaymentAttemptService::class);
        $first = $service->open($user, $hold, 100000, [], null);
        $first->update(['status' => 'verified', 'provider_transaction_id' => '123456789']);

        try {
            $service->open($user, $hold, 100000, [], null);
            $this->fail('A second checkout was opened after the provider confirmed payment.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_attempts', 1);
            $this->assertSame('verified', $first->fresh()->status);
        }
    }

    public function test_released_hold_cannot_open_a_provider_attempt(): void
    {
        $user = User::factory()->create();
        $hold = $this->hold($user, $this->showtime());
        Cache::forget("booking-hold:{$hold['showtime_id']}:A1");

        try {
            app(PaymentAttemptService::class)->open($user, $hold, 100000, [], null);
            $this->fail('A released hold was sent to the provider.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_attempts', 0);
        }
    }

    public function test_expired_or_foreign_hold_cannot_open_attempt(): void
    {
        $user = User::factory()->create();
        $showtime = $this->showtime();
        $service = app(PaymentAttemptService::class);
        foreach ([['expires_at' => now()->subSecond()->timestamp], ['user_id' => 0]] as $change) {
            try {
                $service->open($user, array_replace($this->hold($user, $showtime), $change), 100000, [], null);
                $this->fail('Invalid hold was accepted.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_attempt_rejects_more_seats_than_checkout_allows(): void
    {
        $user = User::factory()->create();
        $hold = $this->hold($user, $this->showtime());
        $hold['seats'] = array_map(fn ($number) => 'A'.$number,
            range(1, (int) config('booking_limits.seats_per_order') + 1));

        $this->expectException(ValidationException::class);
        app(PaymentAttemptService::class)->open($user, $hold, 100000, [], null);
    }

    public function test_migration_rollback_refuses_to_delete_payment_history(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentAttemptService::class);
        $service->open($user, $this->hold($user, $this->showtime()), 100000, [], null);
        $migration = require database_path('migrations/2026_12_06_000005_create_payment_attempts.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_real_vnpay_is_available_only_with_explicit_https_merchant_configuration(): void
    {
        PaymentMethod::where('code', 'onepay')->firstOrFail()->update(['is_online' => true, 'is_enabled' => true]);
        $vnpay = PaymentMethod::where('code', 'vnpay')->firstOrFail();
        $vnpay->update(['is_online' => true, 'is_enabled' => true]);
        config()->set('payments.demo_enabled', false);
        config()->set('payments.vnpay.checkout_enabled', true);
        config()->set('payments.vnpay.merchant_code', 'TESTCODE');
        config()->set('payments.vnpay.hash_secret', 'qa-secret-only');
        config()->set('app.url', 'https://cinema.example');

        $this->assertSame(['vnpay'], PaymentMethod::onlineCodes());
        $this->assertTrue(PaymentMethod::onlineEnabled('vnpay'));
        $this->assertFalse($vnpay->isDemo());

        config()->set('app.env', 'production');
        $this->assertSame([], PaymentMethod::onlineCodes(), 'Production must not send customers to the sandbox endpoint.');
        config()->set('app.env', 'prod');
        $this->assertSame([], PaymentMethod::onlineCodes(), 'Production aliases must not send customers to the sandbox endpoint.');
        config()->set('app.env', 'testing');

        config()->set('app.url', 'http://cinema.example');
        $this->assertSame([], PaymentMethod::onlineCodes());
        config()->set('app.url', 'https://cinema.example');
        config()->set('payments.vnpay.hash_secret', null);
        $this->assertSame([], PaymentMethod::onlineCodes());
        config()->set('payments.vnpay.hash_secret', 'qa-secret-only');
        config()->set('payments.vnpay.checkout_enabled', false);
        $this->assertSame([], PaymentMethod::onlineCodes());
    }
}
