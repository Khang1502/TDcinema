<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\User;
use App\Payments\OnlineCheckoutRequest;
use App\Services\BookingHoldService;
use App\Services\OnlineOrderFinalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OnlineOrderFinalizerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function checkout(): OnlineCheckoutRequest
    {
        $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'Finalizer QA', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D', 'total_seats' => 1]);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1,
            'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
        $movie = Movie::create(['title' => 'Finalizer QA', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 100000, 'status' => 'active']);
        $food = FoodItem::create(['name' => 'QA Bắp', 'price' => 20000, 'status' => 'available']);
        $this->actingAs($user);
        $hold = app(BookingHoldService::class)->start($user->id, $showtime->id, collect(['A1']));
        session()->forget('booking.hold');

        return new OnlineCheckoutRequest($user->id, $showtime->id, ['A1'],
            [$food->id => ['quantity' => 1, 'price' => '20000.00']], null,
            120000, 'finalizer-qa-1', 'vnpay', $hold['token'], $hold['expires_at']);
    }

    public function test_finalizes_without_browser_session_and_duplicate_returns_same_order(): void
    {
        $checkout = $this->checkout();
        $service = app(OnlineOrderFinalizer::class);
        $first = $service->finalize($checkout);
        $second = $service->finalize($checkout);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('120000.00', $first->total_amount);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('food_orders', 1);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_changed_quote_cannot_issue_a_ticket_after_payment(): void
    {
        $checkout = $this->checkout();
        $checkout = $checkout->withAmountVnd(119999);
        $this->expectException(ValidationException::class);
        try {
            app(OnlineOrderFinalizer::class)->finalize($checkout);
        } finally {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('tickets', 0);
        }
    }

    public function test_missing_hold_token_cannot_issue_a_ticket(): void
    {
        $checkout = $this->checkout();
        $checkout = $checkout->withHoldToken('other-token');
        $this->expectException(ValidationException::class);
        try {
            app(OnlineOrderFinalizer::class)->finalize($checkout);
        } finally {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('tickets', 0);
        }
    }

    public function test_changed_combo_unit_price_requires_new_customer_confirmation_even_if_total_matches(): void
    {
        $checkout = $this->checkout();
        FoodItem::firstOrFail()->update(['price' => 30000]);
        $checkout = $checkout->withAmountVnd(130000);

        $this->expectException(ValidationException::class);
        try {
            app(OnlineOrderFinalizer::class)->finalize($checkout);
        } finally {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('tickets', 0);
        }
    }

    public function test_reused_idempotency_key_cannot_claim_an_order_with_a_different_amount(): void
    {
        $checkout = $this->checkout();
        $service = app(OnlineOrderFinalizer::class);
        $service->finalize($checkout);

        $this->expectException(ValidationException::class);
        $service->finalize($checkout->withAmountVnd(1));
    }
}
