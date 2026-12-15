<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use App\Payments\OnlineCheckoutRequest;
use App\Services\BookingHoldService;
use App\Services\OnlineOrderFinalizer;
use App\Support\MoneyAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatResaleAfterCancellationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function showtimeAndSeat(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp thử bán lại', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim thử bán lại', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active',
        ]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);

        return [$showtime, $seat];
    }

    public function test_cancelled_ticket_keeps_history_and_allows_a_new_ticket_for_the_same_seat(): void
    {
        [$showtime, $seat] = $this->showtimeAndSeat();
        $customer = User::factory()->create(['role' => 'customer']);
        $old = Ticket::create([
            'user_id' => $customer->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now(),
        ]);
        $old->update(['status' => 'cancelled', 'cancellation_reason' => 'Khách đổi ý']);

        $replacement = Ticket::create([
            'user_id' => $customer->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now(),
        ]);

        $this->assertNotSame($old->id, $replacement->id);
        $this->assertDatabaseCount('tickets', 2);
        $this->assertDatabaseHas('tickets', ['id' => $old->id, 'status' => 'cancelled']);
    }

    public function test_two_active_tickets_still_cannot_claim_the_same_seat(): void
    {
        [$showtime, $seat] = $this->showtimeAndSeat();
        $customer = User::factory()->create(['role' => 'customer']);
        $attributes = [
            'user_id' => $customer->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now(),
        ];
        Ticket::create($attributes);

        $this->expectException(\Illuminate\Database\QueryException::class);
        Ticket::create($attributes);
    }

    public function test_refund_approval_releases_seat_for_new_paid_order_without_changing_original_history(): void
    {
        [$showtime, $seat] = $this->showtimeAndSeat();
        $firstBuyer = User::factory()->create(['role' => 'customer']);
        $secondBuyer = User::factory()->create(['role' => 'customer']);
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $showtime->room->cinema_id]);
        $oldOrder = Order::create(['user_id' => $firstBuyer->id,
            'cinema_id' => $showtime->room->cinema_id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => '80000.00', 'paid_at' => now()]);
        $oldTicket = Ticket::create(['order_id' => $oldOrder->id,
            'user_id' => $firstBuyer->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => '80000.00',
            'status' => 'confirmed', 'qr_code' => $oldOrder->qr_token,
            'booked_at' => now()]);
        $oldPayment = Payment::create(['order_id' => $oldOrder->id,
            'ticket_id' => $oldTicket->id, 'amount' => '80000.00',
            'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $refund = RefundRequest::create(['order_id' => $oldOrder->id,
            'ticket_id' => $oldTicket->id, 'payment_id' => $oldPayment->id,
            'cinema_id' => $showtime->room->cinema_id, 'requested_by' => $manager->id,
            'amount' => '80000.00', 'status' => 'pending',
            'reason' => 'Khách đổi lịch trước giờ chiếu']);

        $this->actingAs($secondBuyer);
        $this->postJson(route('booking.hold', $showtime), ['seats' => ['A1']])
            ->assertStatus(422);
        $hold = app(BookingHoldService::class)->start($secondBuyer->id,
            $showtime->id, collect(['A1']));
        $checkout = new OnlineCheckoutRequest($secondBuyer->id, $showtime->id,
            ['A1'], [], null, 80000, (string) Str::uuid(), 'bank_transfer',
            $hold['token'], $hold['expires_at']);
        try {
            app(OnlineOrderFinalizer::class)->finalize($checkout);
            $this->fail('An active ticket should block another paid booking.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('seats', $exception->errors());
        }
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        app(BookingHoldService::class)->release();

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))
            ->assertSessionHas('success');
        $this->actingAs($secondBuyer);
        $this->postJson(route('booking.hold', $showtime), ['seats' => ['A1']])
            ->assertOk()->assertJsonStructure(['redirect', 'expires_at']);
        $hold = session('booking.hold');
        $this->assertIsArray($hold);
        $checkout = new OnlineCheckoutRequest($secondBuyer->id, $showtime->id,
            ['A1'], [], null, 80000, (string) Str::uuid(), 'bank_transfer',
            $hold['token'], $hold['expires_at']);
        $newOrder = app(OnlineOrderFinalizer::class)->finalize($checkout);
        $newTicket = $newOrder->tickets()->firstOrFail();
        $newPayment = $newOrder->payments()->firstOrFail();

        $this->assertNotSame($oldOrder->id, $newOrder->id);
        $this->assertNotSame($oldTicket->id, $newTicket->id);
        $this->assertNotSame($oldPayment->id, $newPayment->id);
        $this->assertNotSame($oldOrder->qr_token, $newOrder->qr_token);
        $this->assertNotSame($oldOrder->public_code, $newOrder->public_code);
        $this->assertSame($oldOrder->public_code, $oldOrder->fresh()->public_code);
        $this->assertSame($newOrder->qr_token, $newTicket->qr_code);
        $this->assertSame($oldOrder->qr_token, $oldTicket->fresh()->qr_code);
        $this->assertSame($showtime->id, $newTicket->showtime_id);
        $this->assertSame($seat->id, $newTicket->seat_id);
        $this->assertSame(1, (int) $newTicket->active_claim);
        $this->assertSame($secondBuyer->id, $newOrder->user_id);
        $this->assertSame('paid', $newOrder->status);
        $this->assertSame('confirmed', $newTicket->status);
        $this->assertSame('paid', $newPayment->status);
        $this->assertSame($newOrder->id, $newPayment->order_id);
        $this->assertSame($newTicket->id, $newPayment->ticket_id);
        $this->assertNull($newPayment->food_order_id);
        $this->assertSame(0, RefundRequest::where('payment_id', $newPayment->id)->count());
        $this->assertSame(8000000, MoneyAmount::toCents((string) $newPayment->amount));
        $this->assertSame('cancelled', $oldTicket->fresh()->status);
        $this->assertNull($oldTicket->fresh()->active_claim);
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertSame($oldOrder->id, $refund->fresh()->order_id);
        $this->assertSame($oldTicket->id, $refund->fresh()->ticket_id);
        $this->assertSame($oldPayment->id, $refund->fresh()->payment_id);
        $this->assertNull($refund->fresh()->settled_at);
        $this->assertSame('paid', $oldPayment->fresh()->status);
        $this->assertSame($oldOrder->id, $oldPayment->fresh()->order_id);
        $this->assertSame($oldTicket->id, $oldPayment->fresh()->ticket_id);
        $this->assertNotNull($oldPayment->fresh()->paid_at);
        $this->assertSame(8000000, MoneyAmount::toCents((string) $oldPayment->fresh()->amount));
        $this->assertSame('paid', $oldOrder->fresh()->status);
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('tickets', 2);
        $this->assertDatabaseCount('payments', 2);
    }
}
