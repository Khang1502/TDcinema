<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\Movie;
use App\Models\RefundRequest;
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

    public function test_redeemed_stars_reduce_paid_amount_once_and_return_after_full_refund(): void
    {
        $original = $this->checkout();
        $user = User::findOrFail($original->userId);
        $user->forceFill(['points' => 1000, 'tier_points' => 0])->save();
        $checkout = new OnlineCheckoutRequest($original->userId, $original->showtimeId,
            $original->seatCodes, [], null, 99000, $original->idempotencyKey,
            'momo', $original->holdToken, $original->holdExpiresAt, 10);

        $service = app(OnlineOrderFinalizer::class);
        $order = $service->finalize($checkout);
        $this->assertSame($order->id, $service->finalize($checkout)->id);
        $this->assertSame('99000.00', $order->total_amount);
        $invoice = $order->invoices()->firstOrFail();
        $this->assertSame(10, (int) $invoice->points_redeemed);
        $this->assertSame(1000, (int) $invoice->redemption_discount_amount);
        $this->assertSame(1089, (int) $user->fresh()->points);
        $this->assertDatabaseCount('membership_transactions', 2);

        $ticket = $order->tickets()->firstOrFail();
        $payment = $order->payments()->firstOrFail();
        $refund = RefundRequest::create([
            'order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $payment->id, 'cinema_id' => $order->cinema_id,
            'amount' => '99000.00', 'status' => 'approved', 'reason' => 'Suất chiếu bị hủy',
        ]);
        app(\App\Services\MembershipService::class)->reverseForRefund($refund, $user);

        $this->assertSame(10, (int) $refund->fresh()->points_restored);
        $this->assertSame(1000, (int) $user->fresh()->points);
        $this->assertDatabaseCount('membership_transactions', 3);
    }

    public function test_redeeming_more_stars_than_available_never_creates_an_order(): void
    {
        $original = $this->checkout();
        $checkout = new OnlineCheckoutRequest($original->userId, $original->showtimeId,
            $original->seatCodes, [], null, 99000, $original->idempotencyKey,
            'momo', $original->holdToken, $original->holdExpiresAt, 10);

        $this->expectException(ValidationException::class);
        try {
            app(OnlineOrderFinalizer::class)->finalize($checkout);
        } finally {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('membership_transactions', 0);
        }
    }

    public function test_partial_ticket_and_food_refunds_restore_all_redeemed_stars_without_double_credit(): void
    {
        $original = $this->checkout();
        $user = User::findOrFail($original->userId);
        $user->forceFill(['points' => 1000, 'tier_points' => 0])->save();
        $checkout = new OnlineCheckoutRequest($original->userId, $original->showtimeId,
            $original->seatCodes, $original->comboItems, null, 119000,
            $original->idempotencyKey, 'momo', $original->holdToken, $original->holdExpiresAt, 10);
        $order = app(OnlineOrderFinalizer::class)->finalize($checkout);
        $ticket = $order->tickets()->firstOrFail();
        $food = $order->foodOrders()->firstOrFail();
        $payments = $order->payments()->get()->keyBy(fn ($payment) => $payment->ticket_id ? 'ticket' : 'food');

        $ticketRefund = RefundRequest::create([
            'order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $payments['ticket']->id, 'cinema_id' => $order->cinema_id,
            'amount' => $payments['ticket']->amount, 'status' => 'approved', 'reason' => 'Hoàn một phần',
        ]);
        app(\App\Services\MembershipService::class)->reverseForRefund($ticketRefund, $user);
        $this->assertGreaterThan(0, $ticketRefund->fresh()->points_restored);
        $this->assertLessThan(10, $ticketRefund->fresh()->points_restored);

        $foodRefund = RefundRequest::create([
            'order_id' => $order->id, 'food_order_id' => $food->id,
            'payment_id' => $payments['food']->id, 'cinema_id' => $order->cinema_id,
            'amount' => $payments['food']->amount, 'status' => 'approved', 'reason' => 'Hoàn phần còn lại',
        ]);
        app(\App\Services\MembershipService::class)->reverseForRefund($foodRefund, $user);
        $this->assertSame(10, (int) $ticketRefund->fresh()->points_restored
            + (int) $foodRefund->fresh()->points_restored);
        $this->assertSame(1000, (int) $user->fresh()->points);
    }
}
