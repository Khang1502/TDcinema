<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketPrintTest extends TestCase
{
    use RefreshDatabase;

    private function booking(string $status = 'confirmed', string $paymentStatus = 'paid'): array
    {
        $customer = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'Rạp In Vé', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng X', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim In Vé', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'C', 'seat_number' => 6]);
        $order = Order::create(['user_id' => $customer->id, 'cinema_id' => $cinema->id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000, 'paid_at' => now()]);
        $ticket = Ticket::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id, 'price' => 80000,
            'qr_code' => $order->qr_token, 'status' => $status, 'booked_at' => now()]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 80000, 'method' => 'cash', 'status' => $paymentStatus,
            'paid_at' => $paymentStatus === 'paid' ? now() : null]);

        return [$customer, $order, $ticket];
    }

    public function test_owner_can_print_paid_ticket_with_public_qr_and_food_details(): void
    {
        [$customer, $order, $ticket] = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo In Vé', 'price' => 20000, 'status' => 'available']);
        $food = FoodOrder::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'ticket_id' => $ticket->id, 'total_price' => 20000,
            'pickup_code' => $order->qr_token, 'status' => 'completed']);
        $food->items()->create(['food_item_id' => $combo->id, 'quantity' => 1,
            'price' => 20000, 'product_name' => 'Combo In Vé']);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 20000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $order->update(['total_amount' => 100000]);

        $this->actingAs($customer)->get('/account/tickets/'.$order->id.'/print')
            ->assertOk()->assertSee('Phim In Vé')->assertSee('Rạp In Vé')
            ->assertSee('Phòng X')->assertSee('C6')->assertSee('Combo In Vé')
            ->assertSee($order->receiptCode())->assertSee('alt="QR check-in', false)
            ->assertDontSee($order->qr_token);
        $this->get(route('customer.tickets'))->assertOk()
            ->assertSee('data-print-url="'.route('customer.tickets.print', ['order' => $order, 'save' => 1]).'"', false)
            ->assertSee('Xem chi tiết vé')->assertSee('Lưu vé')
            ->assertDontSee('Xem mã check-in')->assertDontSee('In / lưu PDF');
        $this->get(route('customer.tickets.print', ['order' => $order, 'save' => 1]))
            ->assertOk()->assertSee("window.addEventListener('load', () => window.print())", false);
    }

    public function test_another_customer_cannot_print_the_order(): void
    {
        [, $order] = $this->booking();
        $other = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);

        $this->actingAs($other)->get('/account/tickets/'.$order->id.'/print')->assertNotFound();
    }

    public function test_unpaid_or_fully_cancelled_order_cannot_print_a_usable_ticket(): void
    {
        [$customer, $order, $ticket] = $this->booking('confirmed', 'failed');
        $this->actingAs($customer)->get('/account/tickets/'.$order->id.'/print')->assertNotFound();
        $ticket->payment()->update(['status' => 'paid', 'paid_at' => now()]);
        $ticket->update(['status' => 'cancelled']);
        $this->get('/account/tickets/'.$order->id.'/print')->assertNotFound();
    }

    public function test_partial_refund_prints_only_remaining_seat_and_labels_original_amount(): void
    {
        [$customer, $order, $cancelled] = $this->booking();
        $seat = Seat::create(['room_id' => $cancelled->seat->room_id,
            'seat_row' => 'C', 'seat_number' => 7]);
        $remaining = Ticket::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'showtime_id' => $cancelled->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'qr_code' => $order->qr_token,
            'status' => 'confirmed', 'booked_at' => now()]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $remaining->id,
            'amount' => 80000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $order->update(['total_amount' => 160000]);
        $cancelled->update(['status' => 'cancelled']);

        $this->actingAs($customer)->get('/account/tickets/'.$order->id.'/print')
            ->assertOk()->assertSee('C7')->assertDontSee('C6')
            ->assertSee('Tổng đơn lúc thanh toán')->assertSee('160.000');
    }

    public function test_used_only_ticket_prints_history_without_usable_qr(): void
    {
        [$customer, $order] = $this->booking('used');

        $this->actingAs($customer)->get('/account/tickets/'.$order->id.'/print')
            ->assertOk()->assertSee('Đã check-in')
            ->assertDontSee('alt="QR check-in', false);
    }

    public function test_missing_public_code_never_prints_internal_qr_token(): void
    {
        [$customer, $order] = $this->booking();
        $order->forceFill(['public_code' => null])->save();

        $this->actingAs($customer)->get('/account/tickets/'.$order->id.'/print')
            ->assertNotFound()->assertDontSee($order->qr_token);
    }

    public function test_history_hides_internal_token_when_public_code_is_missing(): void
    {
        [$customer, $order] = $this->booking();
        $order->forceFill(['public_code' => null])->save();

        $this->actingAs($customer)->get(route('customer.tickets'))
            ->assertOk()->assertDontSee($order->qr_token)
            ->assertDontSee(route('customer.tickets.print', $order))
            ->assertSee('data-email-url=""', false);
    }

    public function test_print_shows_partial_food_fulfilment_per_item(): void
    {
        [$customer, $order, $ticket] = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo Giao Lẻ', 'price' => 20000, 'status' => 'available']);
        $food = FoodOrder::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'ticket_id' => $ticket->id, 'total_price' => 40000,
            'pickup_code' => $order->qr_token, 'status' => 'completed']);
        $food->items()->create(['food_item_id' => $combo->id, 'quantity' => 2,
            'fulfilled_quantity' => 1, 'price' => 20000, 'product_name' => 'Combo Giao Lẻ']);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 40000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

        $this->actingAs($customer)->get(route('customer.tickets.print', $order))
            ->assertOk()->assertSee('Đã giao 1/2')->assertDontSee('Đã nhận đủ');
    }

    public function test_confirmation_page_uses_account_ticket_link_instead_of_placeholder(): void
    {
        [, $order, $ticket] = $this->booking();
        $html = view('frontend.booking.confirm', [
            'success' => true, 'demoPayment' => false,
            'showtime' => $ticket->showtime, 'selectedSeats' => collect(['C6']),
            'ticketTotal' => 80000, 'comboTotal' => 0, 'grandTotal' => 80000,
            'promoDiscount' => 0, 'pointsEarned' => 0,
            'bookingCode' => $order->receiptCode(), 'qrUrl' => null,
            'orderId' => $order->id,
        ])->render();

        $this->assertStringContainsString('href="'.route('customer.tickets').'"', $html);
        $this->assertStringNotContainsString('href="#"', $html);
        $this->assertStringContainsString('href="'.route('customer.tickets.print', $order).'"', $html);
        $this->assertStringNotContainsString('onclick="window.print()"', $html);
    }
}
