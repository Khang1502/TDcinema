<?php

namespace Tests\Feature;

use App\Mail\TicketConfirmationMail;
use App\Models\Cinema;
use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentAllocationService;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TicketEmailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function booking(string $ticketStatus = 'confirmed', string $paymentStatus = 'paid'): array
    {
        $customer = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'Rạp Vé Mail '.(Cinema::count() + 1), 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim Xác Nhận', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'C', 'seat_number' => 6]);
        $order = Order::create(['user_id' => $customer->id, 'cinema_id' => $cinema->id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000, 'paid_at' => now()]);
        $ticket = Ticket::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id, 'price' => 80000,
            'qr_code' => $order->qr_token, 'status' => $ticketStatus, 'booked_at' => now()]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 80000, 'method' => 'cash', 'status' => $paymentStatus,
            'paid_at' => $paymentStatus === 'paid' ? now() : null]);

        return [$customer, $order, $ticket];
    }

    public function test_owner_can_resend_paid_ticket_with_public_code_and_showtime_details(): void
    {
        Mail::fake();
        [$customer, $order, $ticket] = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo Mail', 'price' => 20000, 'status' => 'available']);
        $foodOrder = FoodOrder::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'ticket_id' => $ticket->id, 'total_price' => 20000,
            'pickup_code' => $order->qr_token, 'status' => 'completed']);
        $foodOrder->items()->create(['food_item_id' => $combo->id, 'quantity' => 2,
            'price' => 10000, 'product_name' => 'Combo Mail']);

        $this->actingAs($customer)->get(route('customer.tickets'))
            ->assertOk()->assertSee('Xem chi tiết vé')->assertSee('Gửi vé về email')
            ->assertSee('data-email-url="'.route('customer.tickets.resend', $order).'"', false);

        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertRedirect()->assertSessionHas('success');

        Mail::assertSent(TicketConfirmationMail::class, function ($mail) use ($customer, $order) {
            $html = $mail->render();

            return $mail->hasTo($customer->email)
                && str_contains($html, 'Phim Xác Nhận')
                && str_contains($html, 'Rạp Vé Mail')
                && str_contains($html, 'Phòng A')
                && str_contains($html, 'C6')
                && str_contains($html, 'Combo Mail')
                && str_contains($html, $order->receiptCode())
                && ! str_contains($html, $order->qr_token);
        });
    }

    public function test_customer_cannot_resend_another_accounts_ticket(): void
    {
        Mail::fake();
        [, $order] = $this->booking();
        $other = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);

        $this->actingAs($other)->post('/account/tickets/'.$order->id.'/resend')->assertNotFound();
        Mail::assertNothingSent();
    }

    public function test_resend_rejects_order_without_a_public_code(): void
    {
        Mail::fake();
        [$customer, $order] = $this->booking();
        $order->forceFill(['public_code' => null])->save();

        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertSessionHasErrors('ticket');
        Mail::assertNothingSent();
    }

    public function test_cancelled_or_unpaid_ticket_is_not_resent(): void
    {
        Mail::fake();
        [$customer, $cancelled] = $this->booking('cancelled');
        [, $unpaid] = $this->booking('confirmed', 'failed');

        $this->actingAs($customer)->post('/account/tickets/'.$cancelled->id.'/resend')
            ->assertRedirect()->assertSessionHasErrors('ticket');
        $unpaid->update(['user_id' => $customer->id]);
        $this->actingAs($customer)->post('/account/tickets/'.$unpaid->id.'/resend')
            ->assertRedirect()->assertSessionHasErrors('ticket');
        Mail::assertNothingSent();
    }

    public function test_resend_is_throttled_without_changing_paid_order(): void
    {
        Mail::fake();
        [$customer, $order] = $this->booking();
        $this->actingAs($customer);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->post('/account/tickets/'.$order->id.'/resend')->assertSessionHas('success');
        }
        $this->post('/account/tickets/'.$order->id.'/resend')->assertStatus(429);
        Mail::assertSent(TicketConfirmationMail::class, 3);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
    }

    public function test_resend_transport_failure_is_reported_without_changing_paid_order(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('mail transport down'));
        [$customer, $order] = $this->booking();

        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertRedirect()->assertSessionHasErrors('ticket');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
    }

    public function test_resend_omits_refunded_food_from_an_otherwise_valid_ticket(): void
    {
        Mail::fake();
        [$customer, $order, $ticket] = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo Đã Hoàn', 'price' => 20000, 'status' => 'available']);
        $foodOrder = FoodOrder::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'ticket_id' => $ticket->id, 'total_price' => 20000,
            'pickup_code' => $order->qr_token, 'status' => 'cancelled']);
        $foodOrder->items()->create(['food_item_id' => $combo->id, 'quantity' => 1,
            'price' => 20000, 'product_name' => 'Combo Đã Hoàn']);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $foodOrder->id,
            'amount' => 20000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertSessionHas('success');
        Mail::assertSent(TicketConfirmationMail::class, fn ($mail) =>
            ! str_contains($mail->render(), 'Combo Đã Hoàn'));
    }

    public function test_resend_after_partial_ticket_refund_labels_original_total_and_only_lists_active_seat(): void
    {
        Mail::fake();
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

        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertSessionHas('success');
        Mail::assertSent(TicketConfirmationMail::class, function ($mail) {
            $html = $mail->render();

            return str_contains($html, 'C7') && ! str_contains($html, 'C6')
                && str_contains($html, 'Tổng đơn lúc thanh toán')
                && str_contains($html, 'chỉ liệt kê vé và bắp nước còn hiệu lực');
        });
    }

    public function test_allocated_shared_capture_marks_food_paid_and_includes_it_in_resend(): void
    {
        Mail::fake();
        [$customer, $order, $ticket] = $this->booking();
        $ticket->payment()->delete();
        $order->update(['total_amount' => 100000]);
        $combo = FoodItem::create(['name' => 'Combo Phân Bổ', 'price' => 20000, 'status' => 'available']);
        $foodOrder = FoodOrder::create(['order_id' => $order->id, 'user_id' => $customer->id,
            'ticket_id' => $ticket->id, 'total_price' => 20000,
            'pickup_code' => $order->qr_token, 'status' => 'completed']);
        $foodOrder->items()->create(['food_item_id' => $combo->id, 'quantity' => 1,
            'price' => 20000, 'product_name' => 'Combo Phân Bổ']);
        $capture = Payment::create(['order_id' => $order->id, 'amount' => 100000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($capture->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
            ['kind' => 'food', 'target_id' => $foodOrder->id, 'amount' => '20000.00'],
        ], $admin, 'EMAIL-ALLOC-1', 'Đối chiếu vé và combo cùng khoản thu');

        $this->assertTrue($foodOrder->fresh()->isReadyForPickup());
        $this->assertTrue(FoodOrder::readyForPickup()->whereKey($foodOrder->id)->exists());
        $this->actingAs($customer)->post('/account/tickets/'.$order->id.'/resend')
            ->assertSessionHas('success');
        Mail::assertSent(TicketConfirmationMail::class, fn ($mail) =>
            str_contains($mail->render(), 'Combo Phân Bổ'));
    }
}
