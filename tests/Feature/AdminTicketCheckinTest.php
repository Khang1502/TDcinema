<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Movie, Order, Payment, Room, Seat, Showtime, Ticket, User};
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTicketCheckinTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_booking_qr_lookup_opens_booking_without_checking_in(): void
    {
        $ticket = $this->ticket();
        $order = Order::create(['cinema_id' => $ticket->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000]);
        $ticket->update(['order_id' => $order->id, 'qr_code' => $order->qr_token]);
        $admin = User::factory()->create(['role' => 'admin']);

        $compact = strtolower(str_replace('-', ' ', $order->public_code));
        $this->actingAs($admin)->post(route('admin.tickets.lookup'), ['code' => $compact])
            ->assertRedirect(route('admin.tickets.show', $ticket).'#ticket-checkin-title');
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertDatabaseCount('ticket_checkins', 0);
    }

    public function test_exact_legacy_qr_lookup_works_but_partial_or_unknown_code_does_not(): void
    {
        $ticket = $this->ticket();
        $ticket->update(['qr_code' => 'LEGACY-BOOKING-ABC']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.lookup'), ['code' => 'LEGACY-BOOKING-ABC'])
            ->assertRedirect(route('admin.tickets.show', $ticket).'#ticket-checkin-title');
        $this->post(route('admin.tickets.lookup'), ['code' => 'BOOKING-ABC'])
            ->assertSessionHasErrors('code');
        $this->post(route('admin.tickets.lookup'), ['code' => 'NOT-FOUND'])
            ->assertSessionHasErrors('code');
    }

    public function test_backfilled_booking_accepts_original_printed_qr_code(): void
    {
        $ticket = $this->ticket();
        $order = Order::create(['cinema_id' => $ticket->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000,
            'legacy_ticket_code' => 'OLD-PRINTED-QR']);
        $ticket->update(['order_id' => $order->id, 'qr_code' => $order->qr_token]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.tickets.lookup'), ['code' => 'OLD-PRINTED-QR'])
            ->assertRedirect(route('admin.tickets.show', $ticket).'#ticket-checkin-title');
        $this->assertSame('confirmed', $ticket->fresh()->status);
    }

    public function test_reused_legacy_qr_cannot_merge_two_customers_on_one_showtime(): void
    {
        $first = $this->ticket();
        $first->update(['qr_code' => 'COLLIDED-QR']);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $other = User::factory()->create(['role' => 'customer']);
        $second = Ticket::create(['user_id' => $other->id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'COLLIDED-QR', 'booked_at' => now()]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.lookup'), ['code' => 'COLLIDED-QR'])
            ->assertSessionHasErrors('code');
        $this->get(route('admin.tickets.show', $first))
            ->assertOk()->assertSee('0/1 ghế đã check-in', false)->assertDontSee('Ghế A2');
        $this->post(route('admin.tickets.booking-checkin', $first), ['selection' => 'all'])
            ->assertSessionHas('success');
        $this->assertSame('used', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_unlinked_guest_tickets_with_reused_qr_are_handled_as_separate_seats(): void
    {
        $first = $this->ticket();
        $first->update(['user_id' => null, 'qr_code' => 'GUEST-OLD-QR']);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['user_id' => null,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'GUEST-OLD-QR', 'booked_at' => now()]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.lookup'), ['code' => 'GUEST-OLD-QR'])
            ->assertSessionHasErrors('code');
        $this->get(route('admin.tickets.show', $first))
            ->assertOk()->assertSee('0/1 ghế đã check-in', false);
        $this->post(route('admin.tickets.booking-checkin', $first), ['selection' => 'all'])
            ->assertSessionHas('success');
        $this->assertSame('used', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_public_code_collision_with_legacy_qr_is_rejected(): void
    {
        $first = $this->ticket();
        $order = Order::create(['cinema_id' => $first->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000]);
        $first->update(['order_id' => $order->id, 'qr_code' => $order->qr_token]);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['user_id' => User::factory()->create()->id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => $order->public_code,
            'booked_at' => now()]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.tickets.lookup'), ['code' => $order->public_code])
            ->assertSessionHasErrors('code');
    }

    public function test_shared_order_cannot_check_in_ticket_owned_by_another_customer(): void
    {
        $first = $this->ticket();
        $order = Order::create(['cinema_id' => $first->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 160000]);
        $first->update(['order_id' => $order->id, 'qr_code' => $order->qr_token]);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['order_id' => $order->id,
            'user_id' => User::factory()->create()->id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => $order->qr_token, 'booked_at' => now()]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $second->id,
            'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.lookup'), ['code' => $order->public_code])
            ->assertSessionHasErrors('code');
        $this->get(route('admin.tickets.show', $first))
            ->assertOk()->assertSee('0/1 ghế đã check-in', false);
        $this->post(route('admin.tickets.booking-checkin', $first), ['selection' => 'all'])
            ->assertSessionHas('success');
        $this->assertSame('used', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_counter_guest_multi_seat_order_scans_as_one_booking(): void
    {
        $first = $this->ticket();
        $order = Order::create(['cinema_id' => $first->showtime->room->cinema_id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 160000]);
        $first->update(['order_id' => $order->id, 'user_id' => null, 'qr_code' => $order->qr_token]);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['order_id' => $order->id, 'user_id' => null,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => $order->qr_token, 'booked_at' => now()]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $second->id,
            'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.lookup'), ['code' => $order->public_code])
            ->assertRedirect(route('admin.tickets.show', $first).'#ticket-checkin-title');
        $this->get(route('admin.tickets.index', ['q' => $order->public_code]))
            ->assertOk()->assertSee('2 vé')->assertSee('Chọn ghế check-in (2 còn lại)');
        $this->get(route('admin.tickets.show', $first))
            ->assertOk()->assertSee('0/2 ghế đã check-in', false);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_lookup_rejects_ambiguous_legacy_qr_and_other_cinema_code(): void
    {
        $first = $this->ticket();
        $second = $this->ticket();
        $first->update(['qr_code' => 'SHARED-LEGACY']);
        $second->update(['qr_code' => 'SHARED-LEGACY']);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff',
            'cinema_id' => $first->showtime->room->cinema_id]);

        $this->actingAs($admin)->post(route('admin.tickets.lookup'), ['code' => 'SHARED-LEGACY'])
            ->assertSessionHasErrors('code');
        $this->actingAs($staff)->post(route('admin.tickets.lookup'), ['code' => 'SHARED-LEGACY'])
            ->assertRedirect(route('admin.tickets.show', $first).'#ticket-checkin-title');
        $second->update(['qr_code' => 'REMOTE-ONLY']);
        $this->post(route('admin.tickets.lookup'), ['code' => 'NO-CODE'])
            ->assertSessionHasErrors('code');
        $this->post(route('admin.tickets.lookup'), ['code' => (string) $second->qr_code])
            ->assertSessionHasErrors('code');
    }

    public function test_customer_cannot_lookup_ticket_qr(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'customer']))
            ->post(route('admin.tickets.lookup'), ['code' => 'ANY-CODE'])
            ->assertForbidden();
    }

    public function test_ticket_list_has_manual_and_camera_lookup_controls(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.tickets.index'))->assertOk()
            ->assertSee('action="'.route('admin.tickets.lookup').'"', false)
            ->assertSee('name="code"', false)
            ->assertSee('Quét QR bằng camera')
            ->assertSee('Nhập mã hoặc dùng máy quét');
    }

    private function ticket(string $status = 'confirmed', ?string $payment = 'paid'): Ticket
    {
        $cinema = Cinema::create(['name' => 'TD Test '.Cinema::count(), 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Room 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim test', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(3),
            'base_price' => 80000, 'status' => 'active',
        ]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create([
            'user_id' => User::factory()->create()->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => $status, 'booked_at' => now(),
        ]);
        if ($payment !== null) {
            Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000, 'method' => 'cash', 'status' => $payment]);
        }
        return $ticket;
    }

    private function allocatedSeats(): array
    {
        $first = $this->ticket();
        $order = Order::create(['cinema_id' => $first->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 160000]);
        $first->update(['order_id' => $order->id, 'qr_code' => 'ALLOCATED-SEATS']);
        $secondSeat = Seat::create(['room_id' => $first->seat->room_id,
            'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['order_id' => $order->id, 'user_id' => $first->user_id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $secondSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'ALLOCATED-SEATS',
            'booked_at' => now()]);
        $payment = $first->payment;
        $payment->update(['order_id' => $order->id, 'amount' => 160000]);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $first->id, 'amount' => '80000.00'],
            ['kind' => 'ticket', 'target_id' => $second->id, 'amount' => '80000.00'],
        ], $admin, 'BANK-SEATS-123', 'Đối chiếu hai ghế cùng lượt đặt');

        return [$first, $second, $admin];
    }

    public function test_documented_shared_payment_makes_both_seats_ready_and_checkinable(): void
    {
        [$first, $second, $admin] = $this->allocatedSeats();
        $this->actingAs($admin);

        $this->get(route('admin.tickets.index', ['payment_status' => 'paid']))
            ->assertOk()->assertViewHas('tickets', fn ($tickets) => $tickets->total() === 2);
        $this->get(route('admin.tickets.index'))
            ->assertOk()->assertViewHas('counts', fn ($counts) => $counts['ready'] === 2);
        $this->get(route('admin.tickets.show', $second))
            ->assertOk()->assertSee('Check-in ghế đã chọn')->assertSee('Đã thanh toán');
        $this->actingAs($first->user)->get(route('customer.tickets'))
            ->assertOk()->assertSee('Tổng tiền vé: 160.000đ')
            ->assertDontSee('Chưa thanh toán');
        $this->actingAs($admin);
        $this->post(route('admin.tickets.booking-checkin', $first),
            ['selection' => 'selected', 'ticket_ids' => [$second->id]])
            ->assertSessionHas('success');
        $this->assertSame('used', $second->fresh()->status);
        $this->assertSame('confirmed', $first->fresh()->status);
    }

    public function test_documented_shared_payment_second_seat_expires_as_no_show(): void
    {
        [$first, $second] = $this->allocatedSeats();
        $first->showtime->update(['start_time' => now()->subHours(3),
            'end_time' => now()->subHour()]);

        $this->assertSame(2, app(\App\Services\TicketExpiryService::class)->expireOverdue());
        $this->assertSame('no_show', $first->fresh()->status);
        $this->assertSame('no_show', $second->fresh()->status);
    }

    public function test_paid_ticket_can_be_viewed_and_checked_in_only_once(): void
    {
        $ticket = $this->ticket();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get('/admin/tickets')->assertOk()->assertSee('Phim test')->assertSee('Chọn ghế check-in');
        $this->get("/admin/tickets/{$ticket->id}")->assertOk()->assertSee('Chọn ghế cần check-in')
            ->assertDontSee('ticket-booking-title')->assertSee('Check-in ghế đã chọn');
        $this->post(route('admin.tickets.status', $ticket), ['status' => 'used'])->assertSessionHasErrors('status');
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->post(route('admin.tickets.booking-checkin', $ticket), ['selection' => 'selected', 'ticket_ids' => [$ticket->id]])->assertSessionHas('success');
        $this->assertSame('used', $ticket->fresh()->status);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Đã check-in toàn bộ ghế')
            ->assertDontSee('Có thể dùng lại mã')
            ->assertDontSee('Check-in ghế đã chọn');
        $this->post(route('admin.tickets.booking-checkin', $ticket), ['selection' => 'selected', 'ticket_ids' => [$ticket->id]])->assertSessionHasErrors('ticket_ids');
    }

    public function test_cancelled_showtime_cannot_check_in_or_mark_paid_ticket_no_show(): void
    {
        $ticket = $this->ticket();
        $ticket->showtime->update(['status' => 'cancelled']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.booking-checkin', $ticket), ['selection' => 'all'])
            ->assertSessionHasErrors('status');
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertDatabaseCount('ticket_checkins', 0);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Suất chiếu đã hủy')->assertDontSee('Check-in ghế đã chọn');
        $this->get(route('admin.tickets.index'))->assertOk()
            ->assertDontSee('Chọn ghế check-in (');
        $this->actingAs($ticket->user)->get(route('customer.tickets'))->assertOk()
            ->assertSee('Suất chiếu đã hủy');

        $ticket->showtime->update(['start_time' => now()->subHours(3),
            'end_time' => now()->subHour()]);
        $this->assertSame(0, app(\App\Services\TicketExpiryService::class)->expireOverdue($ticket->id));
        $this->assertSame('confirmed', $ticket->fresh()->status);
    }

    public function test_a_failed_payment_attempt_does_not_hide_a_valid_paid_ticket(): void
    {
        $paidFirst = $this->ticket();
        Payment::create(['ticket_id' => $paidFirst->id, 'amount' => 80000,
            'method' => 'cash', 'status' => 'failed']);
        $failedFirst = $this->ticket('confirmed', 'failed');
        Payment::create(['ticket_id' => $failedFirst->id, 'amount' => 80000,
            'method' => 'cash', 'status' => 'paid']);
        $food = FoodOrder::create([
            'user_id' => $failedFirst->user_id, 'ticket_id' => $failedFirst->id,
            'total_price' => 35000, 'pickup_code' => 'LEGACY-PAID', 'status' => 'completed',
        ]);
        $combo = FoodItem::create(['name' => 'Combo lịch sử', 'price' => 35000, 'status' => 'available']);
        $food->items()->create(['food_item_id' => $combo->id, 'quantity' => 1, 'price' => 35000]);
        $this->assertTrue($food->isReadyForPickup());

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.tickets.index', ['status' => 'confirmed', 'payment_status' => 'paid']))
            ->assertOk()->assertViewHas('tickets', fn ($tickets) => $tickets->total() === 2);
        $this->get(route('admin.tickets.index', ['payment_status' => 'failed']))
            ->assertOk()->assertViewHas('tickets', fn ($tickets) => $tickets->total() === 0);
        $this->get(route('admin.tickets.show', $failedFirst))
            ->assertOk()->assertSee('Check-in ghế đã chọn');
        $this->get(route('admin.tickets.show', $paidFirst))
            ->assertOk()->assertSee('Check-in ghế đã chọn');
        $this->actingAs($failedFirst->user)->get(route('customer.tickets'))
            ->assertOk()->assertSee('Chưa check-in')->assertDontSee('Chưa thanh toán');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post(route('admin.food-orders.fulfill', $food))->assertSessionHas('success');
        $this->assertNotNull($food->fresh()->fulfilled_at);

        foreach ([$paidFirst, $failedFirst] as $ticket) {
            $this->post(route('admin.tickets.booking-checkin', $ticket),
                ['selection' => 'selected', 'ticket_ids' => [$ticket->id]])
                ->assertSessionHas('success');
            $this->assertSame('used', $ticket->fresh()->status);
        }
        $this->assertDatabaseCount('ticket_checkins', 2);
    }

    public function test_overdue_paid_ticket_is_no_show_while_unpaid_ticket_expires_without_refund(): void
    {
        $paid = $this->ticket('confirmed', 'paid');
        $paidPending = $this->ticket('pending', 'paid');
        $unpaid = $this->ticket('confirmed', 'failed');
        $pending = $this->ticket('pending', null);
        $used = $this->ticket('used', 'paid');
        foreach ([$paid, $paidPending, $unpaid, $pending, $used] as $ticket) {
            $ticket->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        }

        $expiry = app(\App\Services\TicketExpiryService::class);
        $this->assertSame(4, $expiry->expireOverdue());
        $this->assertSame('no_show', $paid->fresh()->status);
        $this->assertSame('no_show', $paidPending->fresh()->status);
        $this->assertSame(1, $paid->fresh()->active_claim);
        $this->assertSame(Ticket::EXPIRED_REASON, $paid->fresh()->cancellation_reason);
        $this->assertSame('paid', $paid->payment->fresh()->status);
        $this->assertSame('cancelled', $unpaid->fresh()->status);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('used', $used->fresh()->status);
        $this->assertSame(0, $expiry->expireOverdue());
    }

    public function test_future_ticket_expiry_does_not_issue_ticket_updates(): void
    {
        $ticket = $this->ticket();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertSame(0, app(\App\Services\TicketExpiryService::class)->expireOverdue($ticket->id));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $ticketUpdates = array_filter($queries, fn ($query) => preg_match('/^update [`"]?tickets/i', $query['query']));
        $this->assertCount(0, $ticketUpdates, 'Future tickets must not acquire write locks during expiry checks.');
    }

    public function test_legacy_expired_cancellation_remains_readable_without_rewriting_history(): void
    {
        $legacy = $this->ticket('cancelled', 'paid');
        $legacy->update(['cancellation_reason' => Ticket::EXPIRED_REASON]);
        $legacy->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.tickets.index', ['status' => 'cancelled']))->assertOk()
            ->assertSee('Ghi chú hủy vé: Vé quá hạn');
        $this->get(route('admin.tickets.show', $legacy))->assertOk()
            ->assertSee('Ghi chú hủy vé: Vé quá hạn');
        $this->assertSame('cancelled', $legacy->fresh()->status);
        $this->assertNull($legacy->fresh()->active_claim);
        $this->assertSame('paid', $legacy->payment->fresh()->status);
    }

    public function test_checkin_rejects_unpaid_failed_refunded_pending_and_cancelled_tickets(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach ([['confirmed', null], ['confirmed', 'failed'], ['confirmed', 'refunded'], ['pending', 'paid'], ['cancelled', 'paid']] as [$status, $payment]) {
            $ticket = $this->ticket($status, $payment);
            $this->from('/admin/tickets')->post(route('admin.tickets.booking-checkin', $ticket), ['selection' => 'all'])
                ->assertSessionHasErrors('status');
            $this->assertSame($status, $ticket->fresh()->status);
        }
        $this->get('/admin/tickets')->assertOk()->assertDontSee('Chọn ghế check-in (');
    }

    public function test_filtered_bulk_checkin_endpoint_is_removed(): void
    {
        $ticket = $this->ticket();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post('/admin/tickets/bulk-checkin', ['q' => '#'.$ticket->id])->assertStatus(405);
        $this->assertSame('confirmed', $ticket->fresh()->status);
    }

    public function test_unpaid_filter_includes_tickets_without_payment(): void
    {
        $ticket = $this->ticket('pending', null);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get('/admin/tickets?payment_status=unpaid')->assertOk()
            ->assertViewHas('tickets', fn ($tickets) => $tickets->contains('id', $ticket->id));
    }

    public function test_shared_booking_completes_remaining_paid_seats_from_prior_partial_checkin(): void
    {
        $first = $this->ticket();
        $first->update(['qr_code' => 'BOOKING-SHARED']);
        $secondSeat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create([
            'user_id' => $first->user_id, 'showtime_id' => $first->showtime_id, 'seat_id' => $secondSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-SHARED', 'booked_at' => now(),
        ]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $unpaidSeat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 3]);
        $unpaid = Ticket::create([
            'user_id' => $first->user_id, 'showtime_id' => $first->showtime_id, 'seat_id' => $unpaidSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-SHARED', 'booked_at' => now(),
        ]);
        $otherShow = $this->ticket();
        $otherShow->update(['qr_code' => 'BOOKING-SHARED']);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.tickets.index', ['q' => 'BOOKING-SHARED']))
            ->assertOk()->assertSee('Lượt đặt BOOKING-SHARED');
        $this->get(route('admin.tickets.show', $first))
            ->assertOk()->assertSee('Check-in toàn bộ 2 ghế còn lại')->assertDontSee('ticket-booking-title');

        $first->update(['status' => 'used']);
        $this->assertSame('used', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
        $this->get(route('admin.tickets.show', $second))->assertSee('Check-in ghế đã chọn');

        $this->post(route('admin.tickets.booking-checkin', $first), ['selection' => 'all'])->assertSessionHas('success');
        $this->assertSame('used', $second->fresh()->status);
        $this->assertSame('confirmed', $unpaid->fresh()->status);
        $this->assertSame('confirmed', $otherShow->fresh()->status);
        $this->post(route('admin.tickets.booking-checkin', $first), ['selection' => 'all'])->assertSessionHasErrors('status');
    }

    public function test_one_shared_code_can_check_in_selected_seats_at_different_times_with_an_audit_record(): void
    {
        $first = $this->ticket();
        $first->update(['qr_code' => 'BOOKING-SELECTED']);
        $secondSeat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create([
            'user_id' => $first->user_id, 'showtime_id' => $first->showtime_id, 'seat_id' => $secondSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-SELECTED', 'booked_at' => now(),
        ]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $staff = User::factory()->create(['role' => 'admin']);
        $this->actingAs($staff);

        $this->get(route('admin.tickets.show', $first))->assertOk()
            ->assertSee('Chọn ghế cần check-in')->assertSee('Ghế A1')->assertSee('Ghế A2');
        $this->post(route('admin.tickets.booking-checkin', $first), [
            'selection' => 'selected', 'ticket_ids' => [$first->id],
        ])->assertSessionHas('success');

        $this->assertSame('used', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
        $this->assertDatabaseHas('ticket_checkins', [
            'ticket_id' => $first->id, 'checked_in_by' => $staff->id, 'selection_type' => 'selected',
        ]);
        $this->get(route('admin.tickets.show', $second))->assertOk()
            ->assertSee('1/2 ghế đã check-in')->assertSee('Ghế A2');

        $this->post(route('admin.tickets.booking-checkin', $first), [
            'selection' => 'selected', 'ticket_ids' => [$second->id],
        ])->assertSessionHas('success');
        $this->assertSame('used', $second->fresh()->status);
        $this->assertDatabaseCount('ticket_checkins', 2);
    }

    public function test_checkin_requires_explicit_selection_and_rejects_a_seat_from_another_booking(): void
    {
        $first = $this->ticket();
        $other = $this->ticket();
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.tickets.booking-checkin', $first))->assertSessionHasErrors('selection');
        $this->post(route('admin.tickets.booking-checkin', $first), [
            'selection' => 'selected', 'ticket_ids' => [$first->id, $other->id],
        ])->assertSessionHasErrors('ticket_ids');
        $this->assertSame('confirmed', $first->fresh()->status);
        $this->assertSame('confirmed', $other->fresh()->status);
    }

    public function test_staff_can_only_see_and_check_in_tickets_at_their_assigned_cinema(): void
    {
        $local = $this->ticket();
        $remote = $this->ticket();
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $local->showtime->room->cinema_id]);
        $this->actingAs($staff);

        $this->get(route('admin.tickets.index'))->assertOk()
            ->assertViewHas('tickets', fn ($tickets) => $tickets->total() === 1 && $tickets->first()->id === $local->id);
        $this->get(route('admin.tickets.show', $remote))->assertForbidden();
        $this->post(route('admin.tickets.booking-checkin', $remote), [
            'selection' => 'selected', 'ticket_ids' => [$remote->id],
        ])->assertForbidden();
        $this->assertSame('confirmed', $remote->fresh()->status);

        $staff->update(['cinema_id' => null]);
        $this->get(route('admin.tickets.index'))->assertForbidden();
    }

    public function test_staff_listing_does_not_expire_a_ticket_from_another_cinema(): void
    {
        $local = $this->ticket();
        $remote = $this->ticket();
        $remote->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $local->showtime->room->cinema_id]);

        $this->actingAs($staff)->get(route('admin.tickets.index'))->assertOk();
        $this->assertSame('confirmed', $remote->fresh()->status);
    }

    public function test_used_ticket_row_can_check_in_remaining_booking_without_seat_summary(): void
    {
        $used = $this->ticket('used');
        $used->update(['qr_code' => 'BOOKING-PARTIAL']);
        $seat = Seat::create(['room_id' => $used->seat->room_id, 'seat_row' => 'C', 'seat_number' => 6]);
        $waiting = Ticket::create([
            'user_id' => $used->user_id, 'showtime_id' => $used->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-PARTIAL', 'booked_at' => now(),
        ]);
        Payment::create(['ticket_id' => $waiting->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $response = $this->get(route('admin.tickets.index', ['status' => 'used']));
        $response->assertOk()->assertViewHas('tickets', fn ($tickets) => $tickets->count() === 1);
        preg_match('/<article class="ad-record ad-ticket-record" data-ticket-id="'.$used->id.'">(.*?)<\/article>/s', $response->getContent(), $row);
        $this->assertNotEmpty($row);
        $this->assertStringContainsString('ad-ticket-action-status', $row[1]);
        $this->assertStringContainsString('Đã check-in', $row[1]);
        $this->assertStringNotContainsString('Vé này:', $row[1]);
        $this->assertGreaterThan(strpos($row[1], 'Chi tiết</a>'), strpos($row[1], 'ad-ticket-action-status'));
        $this->assertStringContainsString('Lượt đặt BOOKING-PARTIAL · 2 vé', $row[1]);
        $this->assertStringContainsString('Chọn ghế check-in (1 còn lại)', $row[1]);
        $this->assertStringNotContainsString('ad-booking-summary', $row[1]);
        $this->assertStringNotContainsString('Ghế C6', $row[1]);

        $this->post(route('admin.tickets.booking-checkin', $used), ['selection' => 'selected', 'ticket_ids' => [$waiting->id]])->assertSessionHas('success');
        $this->assertSame('used', $waiting->fresh()->status);
        $this->get(route('admin.tickets.index', ['status' => 'used']))
            ->assertDontSee('ad-booking-summary')
            ->assertDontSee('Chọn ghế check-in (1 còn lại)');
    }

    public function test_any_seat_in_booking_shows_shared_combo_with_food_checkin_and_images(): void
    {
        $first = $this->ticket();
        $first->update(['qr_code' => 'BOOKING-WITH-COMBO']);
        $first->showtime->movie->update(['poster_path' => 'https://example.test/movie-poster.jpg']);
        $seat = Seat::create(['room_id' => $first->seat->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create([
            'user_id' => $first->user_id, 'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-WITH-COMBO', 'booked_at' => now(),
        ]);
        Payment::create(['ticket_id' => $second->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $combo = FoodItem::create([
            'name' => 'Combo bắp nước', 'price' => 35000, 'image' => 'https://example.test/combo.jpg', 'status' => 'available',
        ]);
        $order = FoodOrder::create([
            'user_id' => $first->user_id, 'ticket_id' => $first->id, 'total_price' => 35000,
            'pickup_code' => 'FCOMBO', 'status' => 'completed',
        ]);
        $order->items()->create(['food_item_id' => $combo->id, 'quantity' => 1, 'price' => 35000]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.tickets.index', ['q' => 'BOOKING-WITH-COMBO']))
            ->assertOk()->assertSee('Có combo đi kèm')->assertSee('https://example.test/movie-poster.jpg');
        $this->get(route('admin.tickets.show', $second))->assertOk()
            ->assertSee('Combo đi kèm lượt đặt')->assertSee('Combo bắp nước')->assertSee('FCOMBO')
            ->assertSee('https://example.test/movie-poster.jpg')
            ->assertSee('https://example.test/combo.jpg')
            ->assertSee(route('admin.food-orders.show', $order))
            ->assertSee(route('admin.food-orders.fulfill', $order))
            ->assertSee('195.000 đ');
        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('https://example.test/combo.jpg')->assertSee('https://example.test/movie-poster.jpg');
        $this->get(route('admin.food-orders.index'))->assertOk()
            ->assertSee('https://example.test/combo.jpg')->assertSee('https://example.test/movie-poster.jpg');
        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('success');
        $this->get(route('admin.tickets.show', $second))->assertDontSee('Xác nhận đã giao combo')
            ->assertSee('ticket-detail__order-status is-complete', false)->assertSee('Đã nhận đủ');
    }

    public function test_paid_no_show_is_separate_from_cancelled_and_cannot_check_in(): void
    {
        $expired = $this->ticket();
        $expired->update(['qr_code' => 'BOOKING-OLD']);
        $showtime = $expired->showtime;
        $showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $seat = Seat::create(['room_id' => $expired->seat->room_id, 'seat_row' => 'B', 'seat_number' => 2]);
        $used = Ticket::create([
            'user_id' => $expired->user_id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'used', 'qr_code' => 'BOOKING-OLD', 'booked_at' => now()->subHours(4),
        ]);
        Payment::create(['ticket_id' => $used->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);
        $future = $this->ticket();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.tickets.index', ['status' => 'no_show']))->assertOk()
            ->assertSee('Đã hủy vì quá hạn suất chiếu')->assertSee('ad-ticket-action-status', false)
            ->assertDontSee('ad-booking-summary');
        $this->get(route('admin.tickets.index', ['status' => 'cancelled']))->assertOk()
            ->assertDontSee('BOOKING-OLD');
        $this->assertSame('no_show', $expired->fresh()->status);
        $this->assertSame(Ticket::EXPIRED_REASON, $expired->fresh()->cancellation_reason);
        $this->assertSame('paid', $expired->payment->fresh()->status);
        $this->assertSame('used', $used->fresh()->status);
        $this->assertSame('confirmed', $future->fresh()->status);
        $this->get(route('admin.tickets.show', $expired))->assertOk()
            ->assertSee('Đã hủy vì quá hạn suất chiếu')->assertDontSee('Check-in ghế đã chọn');
        $this->get(route('admin.tickets.show', $used))->assertOk()->assertDontSee('ticket-booking-title');
        $this->post(route('admin.tickets.status', $expired), ['status' => 'used'])->assertSessionHasErrors('status');
        $this->post(route('admin.tickets.status', $expired), ['status' => 'cancelled'])->assertSessionHasErrors('status');
        $this->assertSame('paid', $expired->payment->fresh()->status);
    }

    public function test_customer_history_and_scheduled_command_mark_overdue_tickets(): void
    {
        $customerTicket = $this->ticket();
        $customerTicket->user->update(['role' => 'customer', 'email_verified_at' => now()]);
        $customerTicket->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $this->actingAs($customerTicket->user)->get(route('customer.tickets'))
            ->assertOk()->assertSee('Đã hủy · Quá hạn suất chiếu');
        $this->assertSame('no_show', $customerTicket->fresh()->status);

        $commandTicket = $this->ticket();
        $commandTicket->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $this->artisan('tickets:expire')->assertExitCode(0);
        $this->assertSame('no_show', $commandTicket->fresh()->status);
    }

    public function test_customer_history_stays_available_when_legacy_ticket_enum_cannot_store_no_show(): void
    {
        $paid = $this->ticket();
        $paid->user->update(['role' => 'customer', 'email_verified_at' => now()]);
        $paid->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $this->app->instance(\App\Services\TicketExpiryService::class, new class extends \App\Services\TicketExpiryService
        {
            public function supportsNoShowStatus(): bool
            {
                return false;
            }
        });

        $this->actingAs($paid->user)->get(route('customer.tickets'))
            ->assertOk()->assertSee('Đã hủy · Quá hạn suất chiếu');
        $this->assertSame('confirmed', $paid->fresh()->status);
        $this->assertSame('paid', $paid->payment->fresh()->status);
    }
}
