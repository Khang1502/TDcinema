<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingCancellationSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function booking(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp chọn hủy '.(Cinema::count() + 1), 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim chọn hủy', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHours(3), 'end_time' => now()->addHours(5),
            'base_price' => 80000, 'status' => 'active']);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 230000]);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $tickets = collect([1, 2])->map(function ($number) use ($room, $showtime, $order) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
            $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
                'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
            Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'amount' => 80000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

            return $ticket;
        });
        $food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $tickets->first()->id,
            'sold_by' => $staff->id, 'total_price' => 70000, 'status' => 'completed']);
        $product = FoodItem::create(['name' => 'Combo chọn hủy', 'price' => 70000, 'status' => 'available']);
        $food->items()->create(['food_item_id' => $product->id, 'quantity' => 1,
            'fulfilled_quantity' => 0, 'price' => 70000, 'product_name' => 'Combo chọn hủy']);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 70000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

        return [$staff, $tickets->first(), $tickets->last(), $food];
    }

    public function test_staff_can_select_one_ticket_without_cancelling_other_items(): void
    {
        [$staff, $first, $second, $food] = $this->booking();
        $this->actingAs($staff)->get(route('admin.tickets.show', $first))->assertOk()
            ->assertSee('Chọn tất cả')->assertSee('Chọn bắp nước');

        $this->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$second->id], 'reason' => 'Khách chỉ hủy một ghế',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $second->id, 'status' => 'pending']);
        $this->assertDatabaseMissing('refund_requests', ['ticket_id' => $first->id]);
        $this->assertDatabaseMissing('refund_requests', ['food_order_id' => $food->id]);
        $this->assertSame('confirmed', $first->fresh()->status);
    }

    public function test_select_all_can_request_both_tickets_and_undelivered_food_together(): void
    {
        [$staff, $first, $second, $food] = $this->booking();
        $this->actingAs($staff)->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$first->id, $second->id], 'food_order_ids' => [$food->id],
            'reason' => 'Khách hủy toàn bộ lượt đặt',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $first->id, 'status' => 'pending']);
        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $second->id, 'status' => 'pending']);
        $this->assertDatabaseHas('refund_requests', ['food_order_id' => $food->id, 'status' => 'pending']);
        $this->assertSame(3, RefundRequest::count());
    }

    public function test_staff_can_request_only_the_undelivered_food(): void
    {
        [$staff, $first, $second, $food] = $this->booking();

        $this->actingAs($staff)->post(route('admin.tickets.cancel-booking', $first), [
            'food_order_ids' => [$food->id], 'reason' => 'Khách không muốn nhận combo',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('refund_requests', ['food_order_id' => $food->id, 'status' => 'pending']);
        $this->assertDatabaseMissing('refund_requests', ['ticket_id' => $first->id]);
        $this->assertDatabaseMissing('refund_requests', ['ticket_id' => $second->id]);
        $this->assertSame('confirmed', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_selection_requires_at_least_one_item_and_rejects_repeat_requests(): void
    {
        [$staff, $first, $second] = $this->booking();
        $this->actingAs($staff)->post(route('admin.tickets.cancel-booking', $first), [
            'reason' => 'Khách yêu cầu hủy vé',
        ])->assertSessionHasErrors(['ticket_ids', 'food_order_ids']);
        $this->assertDatabaseCount('refund_requests', 0);

        $this->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$first->id], 'reason' => 'Khách yêu cầu hủy vé',
        ])->assertSessionHas('success');
        $this->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$first->id, $second->id], 'reason' => 'Khách yêu cầu hủy vé',
        ])->assertSessionHasErrors();
        $this->assertDatabaseCount('refund_requests', 1);
    }

    public function test_invalid_food_selection_rolls_back_ticket_request(): void
    {
        [$staff, $first, , $food] = $this->booking();
        $food->items()->first()->update(['fulfilled_quantity' => 1]);

        $this->actingAs($staff)->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$first->id], 'food_order_ids' => [$food->id],
            'reason' => 'Khách muốn hủy hết đơn',
        ])->assertSessionHasErrors();

        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_cannot_select_ticket_outside_the_booking(): void
    {
        [$staff, $first] = $this->booking();
        [, $remote] = $this->booking();

        $this->actingAs($staff)->post(route('admin.tickets.cancel-booking', $first), [
            'ticket_ids' => [$first->id, $remote->id], 'reason' => 'Khách muốn hủy vé',
        ])->assertSessionHasErrors('ticket_ids');

        $this->assertDatabaseCount('refund_requests', 0);
    }
}
