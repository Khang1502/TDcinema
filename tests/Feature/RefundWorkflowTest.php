<?php

namespace Tests\Feature;

use App\Models\{CashierShift, Cinema, FoodOrder, Invoice, MembershipSetting, Movie, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\MembershipService;
use App\Services\PaymentAllocationService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RefundWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function paidTicket(): Ticket
    {
        $cinema = Cinema::create(['name' => 'Rạp hoàn vé '.(Cinema::count() + 1), 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim hoàn vé', 'duration' => 100, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHours(3), 'end_time' => now()->addHours(5),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['showtime_id' => $show->id, 'seat_id' => $seat->id, 'price' => 80000,
            'status' => 'confirmed', 'booked_at' => now()]);
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        return $ticket;
    }

    public function test_staff_ticket_refund_requests_appear_in_manager_and_admin_inbox_for_the_correct_cinema(): void
    {
        $local = $this->paidTicket();
        $remote = $this->paidTicket();
        $localCinemaId = $local->showtime->room->cinema_id;
        $remoteCinemaId = $remote->showtime->room->cinema_id;
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $localCinemaId]);
        $remoteStaff = User::factory()->create(['role' => 'staff', 'cinema_id' => $remoteCinemaId]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $localCinemaId]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($staff)->post(route('admin.tickets.status', $local),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn vé'])->assertSessionHas('success');
        $this->actingAs($remoteStaff)->post(route('admin.tickets.status', $remote),
            ['status' => 'cancelled', 'reason' => 'Khách cần hủy vé'])->assertSessionHas('success');
        $localRefund = $local->refundRequests()->firstOrFail();
        $remoteRefund = $remote->refundRequests()->firstOrFail();

        $this->actingAs($manager)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Yêu cầu')->assertSee('data-staff-request-count')
            ->assertSee(route('admin.tickets.show', $local))
            ->assertDontSee(route('admin.tickets.show', $remote));
        $this->get(route('admin.staff-requests.index'))->assertOk()
            ->assertSee('Vé #'.$local->id)->assertDontSee('Vé #'.$remote->id);
        $this->getJson(route('admin.staff-requests.summary'))->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('latest_id', $localRefund->id);

        $this->actingAs($admin)->getJson(route('admin.staff-requests.summary'))->assertOk()
            ->assertJsonPath('count', 2)->assertJsonPath('latest_id', $remoteRefund->id);
        $this->actingAs($staff)->get(route('admin.staff-requests.index'))->assertForbidden();
        $this->getJson(route('admin.staff-requests.summary'))->assertForbidden();
    }

    public function test_admin_and_manager_ticket_refund_requests_also_appear_in_the_approval_inbox(): void
    {
        $adminTicket = $this->paidTicket();
        $managerTicket = $this->paidTicket();
        $admin = User::factory()->create(['role' => 'admin']);
        $localManager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $managerTicket->showtime->room->cinema_id]);

        $this->actingAs($admin)->post(route('admin.tickets.cancel-booking', $adminTicket),
            ['ticket_ids' => [$adminTicket->id], 'reason' => 'Khách muốn hủy vé tại quầy'])->assertSessionHas('success');
        $this->actingAs($localManager)->post(route('admin.tickets.cancel-booking', $managerTicket),
            ['ticket_ids' => [$managerTicket->id], 'reason' => 'Khách muốn hoàn vé tại quầy'])->assertSessionHas('success');

        $this->getJson(route('admin.staff-requests.summary'))->assertOk()->assertJsonPath('count', 1);
        $this->get(route('admin.staff-requests.index'))->assertOk()
            ->assertSee('Yêu cầu')->assertSee('Vé #'.$managerTicket->id)
            ->assertDontSee('Vé #'.$adminTicket->id);

        $this->actingAs($admin)->getJson(route('admin.staff-requests.summary'))
            ->assertOk()->assertJsonPath('count', 2);
        $this->get(route('admin.staff-requests.index'))->assertOk()
            ->assertSee('Vé #'.$adminTicket->id)->assertSee('Vé #'.$managerTicket->id);
    }

    public function test_cash_refund_approval_does_not_require_open_shift_or_claim_money_was_paid(): void
    {
        $ticket = $this->paidTicket();
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();

        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Đã duyệt · chờ xác nhận chi')
            ->assertSee('Nhân viên đang trực ca tại rạp')
            ->assertDontSee(route('admin.refunds.settle', $refund));
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertNull($refund->fresh()->cashier_shift_id);
        $this->assertSame('cancelled', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
    }

    public function test_manager_can_reject_one_ticket_refund_with_reason_and_staff_cannot_request_again(): void
    {
        $ticket = $this->paidTicket();
        $cinemaId = $ticket->showtime->room->cinema_id;
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinemaId]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemaId]);
        $this->actingAs($staff)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hủy vé'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();

        $this->post(route('admin.refunds.reject', $refund), ['rejection_reason' => 'Không đúng điều kiện'])->assertForbidden();
        $this->actingAs($manager)->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Từ chối hoàn tiền');
        $this->post(route('admin.refunds.reject', $refund), ['rejection_reason' => 'x'])
            ->assertSessionHasErrors('rejection_reason');
        $this->post(route('admin.refunds.reject', $refund),
            ['rejection_reason' => 'Vé không đáp ứng điều kiện hoàn tiền'])->assertSessionHas('success');
        $this->assertSame('rejected', $refund->fresh()->status);
        $this->assertSame($manager->id, $refund->fresh()->rejected_by);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Vé không đáp ứng điều kiện hoàn tiền')
            ->assertDontSee(route('admin.tickets.status', $ticket));
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHasErrors('refund');
        $this->post(route('admin.refunds.reject', $refund),
            ['rejection_reason' => 'Lý do khác'])->assertSessionHasErrors('refund');

        $this->actingAs($staff)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Thử yêu cầu lần nữa'])->assertSessionHasErrors('status');
        $this->assertSame(1, $ticket->refundRequests()->count());
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Vé không đáp ứng điều kiện hoàn tiền')
            ->assertDontSee('Gửi yêu cầu hủy/hoàn');
    }

    public function test_approval_does_not_reduce_cash_or_revenue_until_money_is_settled(): void
    {
        $ticket = $this->paidTicket();
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $shift = CashierShift::create(['cashier_id' => $manager->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');

        $this->assertEquals(100000, $shift->fresh()->expectedCash());
        $report = app(\App\Services\RevenueReportService::class)->build([
            'from' => today()->toDateString(), 'to' => today()->toDateString(),
            'cinema_id' => $ticket->showtime->room->cinema_id, 'movie_id' => null,
        ]);
        $this->assertEquals(0, $report['summary']['refunded']);
    }

    public function test_cash_refund_settlement_requires_shift_and_records_one_actual_disbursement(): void
    {
        $ticket = $this->paidTicket();
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');

        $this->post(route('admin.refunds.settle', $refund), ['cash_handed_over' => '1'])->assertForbidden();
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($staff)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Hoàn tiền mặt cần chi')->assertSee('Vé #'.$ticket->id)
            ->assertSee(route('admin.tickets.show', $ticket));
        $this->actingAs($staff)->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('tham gia ca thu ngân')->assertDontSee('Xác nhận đã trả tiền và cấp phiếu chi');
        $this->post(route('admin.refunds.settle', $refund))->assertSessionHasErrors('shift');
        $shift = CashierShift::create(['cashier_id' => $staff->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Xác nhận đã trả tiền và cấp phiếu chi');
        $this->get(route('admin.refunds.receipt', $refund))->assertNotFound();
        $this->post(route('admin.refunds.settle', $refund))->assertSessionHasErrors('cash_handed_over');
        $this->post(route('admin.refunds.settle', $refund), ['cash_handed_over' => '1', 'settlement_reference' => 'FAKE-REF'])
            ->assertRedirect(route('admin.refunds.receipt', $refund))->assertSessionHas('success');
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Đã hoàn tiền')
            ->assertDontSee(route('admin.refunds.settle', $refund));
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Hiện không có khoản hoàn tiền mặt nào đang chờ chi tại rạp này.');
        $this->assertSame($staff->id, $refund->fresh()->settled_by);
        $this->assertNotNull($refund->fresh()->settled_at);
        $this->assertSame($shift->id, $refund->fresh()->cashier_shift_id);
        $receiptCode = \App\Support\CashRefundReceipt::reference($refund->id, $refund->fresh()->settled_at);
        $this->assertSame($receiptCode, $refund->fresh()->settlement_reference);
        $this->get(route('admin.refunds.receipt', $refund))->assertOk()
            ->assertSee($receiptCode)->assertSee('80.000 đ')->assertSee('Người nhận tiền');
        $this->actingAs($staff)->get(route('admin.refunds.receipt', $refund))->assertOk();
        $remoteCinema = Cinema::create(['name' => 'Rạp khác', 'address' => '2 Test', 'city' => 'HCM']);
        $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $remoteCinema->id]))
            ->get(route('admin.refunds.receipt', $refund))->assertForbidden();
        $this->actingAs($staff);
        $this->assertEquals(20000, $shift->fresh()->expectedCash());
        $this->post(route('admin.refunds.settle', $refund))->assertSessionHasErrors('refund');
    }

    public function test_bank_refund_settlement_requires_transfer_reference(): void
    {
        $ticket = $this->paidTicket();
        $ticket->payment->update(['method' => 'bank_transfer']);
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');

        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($staff)->post(route('admin.refunds.settle', $refund),
            ['settlement_reference' => 'STAFF-CANNOT-TRANSFER'])->assertForbidden();
        $this->assertNull($refund->fresh()->settled_at);
        $this->actingAs($manager);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee($refund->referenceCode())
            ->assertSee('Mã giao dịch hoàn do ngân hàng cung cấp');
        $this->post(route('admin.refunds.settle', $refund))->assertSessionHasErrors('settlement_reference');
        $this->post(route('admin.refunds.settle', $refund),
            ['refund_code' => 'TD-REF-WRONG', 'settlement_reference' => 'BANK-REF-123'])
            ->assertSessionHasErrors('refund_code');
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertNull($refund->fresh()->settled_at);
        $this->post(route('admin.refunds.settle', $refund), ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'BANK-REF-123'])
            ->assertSessionHas('success');
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->assertSame('BANK-REF-123', $refund->fresh()->settlement_reference);
        $this->get(route('admin.refunds.receipt', $refund))->assertNotFound();
    }

    public function test_manager_cannot_approve_or_settle_refund_with_forged_local_cinema_id(): void
    {
        $local = $this->paidTicket();
        $remote = $this->paidTicket();
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $local->showtime->room->cinema_id]);
        $refund = \App\Models\RefundRequest::create([
            'ticket_id' => $remote->id, 'payment_id' => $remote->payment->id,
            'cinema_id' => $local->showtime->room->cinema_id, 'amount' => 80000,
            'status' => 'pending', 'reason' => 'Yêu cầu giả rạp',
        ]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertForbidden();
        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->post(route('admin.refunds.settle', $refund))->assertForbidden();
    }

    public function test_manager_cannot_approve_refund_for_payment_belonging_to_remote_order(): void
    {
        $ticket = $this->paidTicket();
        $remote = Cinema::create(['name' => 'Rạp đơn hàng khác', 'address' => 'Test', 'city' => 'HCM']);
        $remoteOrder = \App\Models\Order::create(['cinema_id' => $remote->id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 80000]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'order_id' => $remoteOrder->id,
            'amount' => 80000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $refund = \App\Models\RefundRequest::create(['ticket_id' => $ticket->id,
            'payment_id' => $payment->id, 'cinema_id' => $ticket->showtime->room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Đối soát rạp']);
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertForbidden();
        $this->assertSame('pending', $refund->fresh()->status);
    }

    public function test_same_cinema_refund_cannot_use_another_tickets_payment(): void
    {
        $ticket = $this->paidTicket();
        $seat = Seat::create(['room_id' => $ticket->showtime->room_id, 'seat_row' => 'A', 'seat_number' => 2]);
        $otherTicket = Ticket::create(['showtime_id' => $ticket->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $otherPayment = Payment::create(['ticket_id' => $otherTicket->id, 'amount' => 80000,
            'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $refund = \App\Models\RefundRequest::create(['ticket_id' => $ticket->id,
            'payment_id' => $otherPayment->id, 'cinema_id' => $ticket->showtime->room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Sai liên kết thanh toán']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $ticket->showtime->room->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertStatus(422);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->post(route('admin.refunds.settle', $refund), ['settlement_reference' => 'BANK-123'])->assertStatus(422);
        $this->assertNull($refund->fresh()->settled_at);
    }

    public function test_ticket_refund_cannot_use_food_payment_from_the_same_order(): void
    {
        $ticket = $this->paidTicket();
        $order = \App\Models\Order::create([
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 120000,
        ]);
        $ticket->update(['order_id' => $order->id]);
        $ticket->payment->update(['order_id' => $order->id]);
        $food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $foodPayment = Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 40000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $refund = RefundRequest::create([
            'order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $foodPayment->id, 'cinema_id' => $order->cinema_id,
            'amount' => 40000, 'status' => 'pending', 'reason' => 'Sai khoản thanh toán',
        ]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $order->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertStatus(422);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertSame('pending', $refund->fresh()->status);

        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->post(route('admin.refunds.settle', $refund),
            ['settlement_reference' => 'BANK-FOOD-REF'])->assertStatus(422);
        $this->assertNull($refund->fresh()->settled_at);
    }

    public function test_ticket_refund_cannot_use_another_seats_dedicated_payment_in_same_order(): void
    {
        $first = $this->paidTicket();
        $room = $first->showtime->room;
        $secondSeat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['showtime_id' => $first->showtime_id, 'seat_id' => $secondSeat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $order = \App\Models\Order::create(['cinema_id' => $room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 160000]);
        $first->update(['order_id' => $order->id]);
        $second->update(['order_id' => $order->id]);
        $first->payment->update(['order_id' => $order->id]);
        $secondPayment = Payment::create(['order_id' => $order->id, 'ticket_id' => $second->id,
            'amount' => 80000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $refund = RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $first->id,
            'payment_id' => $secondPayment->id, 'cinema_id' => $room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Sai khoản vé trong lượt']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $room->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertStatus(422);
        $this->assertSame('confirmed', $first->fresh()->status);
        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->post(route('admin.refunds.settle', $refund),
            ['settlement_reference' => 'BANK-SEAT-REF'])->assertStatus(422);
        $this->assertNull($refund->fresh()->settled_at);
    }

    public function test_unpaid_seat_cannot_refund_another_seats_paid_capture_in_same_order(): void
    {
        $paid = $this->paidTicket();
        $room = $paid->showtime->room;
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $unpaid = Ticket::create(['showtime_id' => $paid->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $order = \App\Models\Order::create(['cinema_id' => $room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000]);
        $paid->update(['order_id' => $order->id]);
        $unpaid->update(['order_id' => $order->id]);
        $paid->payment->update(['order_id' => $order->id]);
        $refund = RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $unpaid->id,
            'payment_id' => $paid->payment->id, 'cinema_id' => $room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Không có khoản thu của ghế này']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $room->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertStatus(422);
        $this->assertSame('confirmed', $unpaid->fresh()->status);
        $this->assertSame('pending', $refund->fresh()->status);

        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->actingAs(User::factory()->create(['role' => 'staff', 'cinema_id' => $room->cinema_id]))
            ->post(route('admin.refunds.settle', $refund),
            ['settlement_reference' => 'BANK-UNPAID-SEAT'])->assertStatus(422);
        $this->assertNull($refund->fresh()->settled_at);
    }

    public function test_legacy_mixed_ticket_and_food_capture_requires_manual_allocation(): void
    {
        $ticket = $this->paidTicket();
        $order = \App\Models\Order::create(['cinema_id' => $ticket->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 120000]);
        $ticket->update(['order_id' => $order->id]);
        $ticket->payment->update(['order_id' => $order->id, 'amount' => 120000]);
        FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $refund = RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id, 'cinema_id' => $order->cinema_id,
            'amount' => 120000, 'status' => 'pending', 'reason' => 'Khoản thu có đồ ăn']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $order->cinema_id]);

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refund))->assertStatus(422);
        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('confirmed', $ticket->fresh()->status);

        $refund->update(['status' => 'approved', 'approved_at' => now()]);
        $this->actingAs(User::factory()->create(['role' => 'staff', 'cinema_id' => $order->cinema_id]))
            ->post(route('admin.refunds.settle', $refund),
            ['settlement_reference' => 'BANK-MIXED-REF'])->assertStatus(422);
        $this->assertNull($refund->fresh()->settled_at);
    }

    public function test_legacy_mixed_capture_does_not_create_unapprovable_refund_request(): void
    {
        $ticket = $this->paidTicket();
        $order = \App\Models\Order::create(['cinema_id' => $ticket->showtime->room->cinema_id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 120000]);
        $ticket->update(['order_id' => $order->id]);
        $ticket->payment->update(['order_id' => $order->id, 'amount' => 120000]);
        FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $order->cinema_id]);

        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn vé'])
            ->assertSessionHasErrors('status');
        $this->assertDatabaseCount('refund_requests', 0);
        $this->assertSame('confirmed', $ticket->fresh()->status);
    }

    public function test_documented_mixed_capture_can_refund_only_the_ticket_share(): void
    {
        $ticket = $this->paidTicket();
        $cinemaId = $ticket->showtime->room->cinema_id;
        $order = \App\Models\Order::create(['cinema_id' => $cinemaId,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 120000]);
        $ticket->update(['order_id' => $order->id]);
        $payment = $ticket->payment;
        $payment->update(['order_id' => $order->id, 'amount' => 120000,
            'method' => 'bank_transfer']);
        $food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemaId]);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '40000.00'],
        ], $manager, 'ARCHIVE-MIXED-1', 'Sao kê và hóa đơn khớp hai phần');

        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn riêng vé'])
            ->assertSessionHas('success');
        $refund = RefundRequest::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertEquals(80000, $refund->amount);
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');
        $this->post(route('admin.refunds.settle', $refund),
            ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'BANK-TICKET-SHARE'])->assertSessionHas('success');
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->assertSame('cancelled', $ticket->fresh()->status);
        $this->assertSame('completed', $food->fresh()->status);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertEquals(40000, 120000 - $refund->fresh()->amount);
    }

    public function test_documented_shared_capture_can_refund_each_seat_once(): void
    {
        $first = $this->paidTicket();
        $cinemaId = $first->showtime->room->cinema_id;
        $seat = Seat::create(['room_id' => $first->showtime->room_id,
            'seat_row' => 'A', 'seat_number' => 2]);
        $order = \App\Models\Order::create(['cinema_id' => $cinemaId,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 120000]);
        $first->update(['order_id' => $order->id]);
        $second = Ticket::create(['order_id' => $order->id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment = $first->payment;
        $payment->update(['order_id' => $order->id, 'amount' => 120000,
            'method' => 'bank_transfer']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemaId]);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $first->id, 'amount' => '60000.00'],
            ['kind' => 'ticket', 'target_id' => $second->id, 'amount' => '60000.00'],
        ], $manager, 'ARCHIVE-SEATS-1', 'Sao kê và hóa đơn chia hai ghế');

        $this->actingAs($manager);
        foreach ([$first, $second] as $ticket) {
            $this->post(route('admin.tickets.status', $ticket),
                ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn ghế'])
                ->assertSessionHas('success');
            $refund = RefundRequest::where('ticket_id', $ticket->id)->firstOrFail();
            $this->assertEquals(60000, $refund->amount);
            $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');
            $this->post(route('admin.refunds.settle', $refund),
                ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'BANK-SEAT-'.$ticket->id])->assertSessionHas('success');
        }
        $this->assertEquals(120000, RefundRequest::settled()->where('payment_id', $payment->id)->sum('amount'));
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_legacy_ticket_with_multiple_paid_captures_requires_reconciliation(): void
    {
        $ticket = $this->paidTicket();
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 10000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $ticket->showtime->room->cinema_id]);

        $this->actingAs($manager)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])
            ->assertSessionHasErrors('status');
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_legacy_shared_capture_requires_manual_allocation_for_another_seat(): void
    {
        $first = $this->paidTicket();
        $room = $first->showtime->room;
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $order = \App\Models\Order::create(['cinema_id' => $room->cinema_id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 80000]);
        $first->update(['order_id' => $order->id]);
        $second->update(['order_id' => $order->id]);
        $first->payment->update(['order_id' => $order->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $room->cinema_id]);
        $refunds = collect([$first, $second])->map(function ($ticket, $index) use ($first, $room, $order) {
            return \App\Models\RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'payment_id' => $first->payment->id, 'cinema_id' => $room->cinema_id,
                'amount' => $index === 0 ? '50000.00' : '40000.00',
                'status' => 'pending', 'reason' => 'Hoàn một phần lượt đặt']);
        });

        $this->actingAs($manager)->post(route('admin.refunds.approve', $refunds[0]))->assertSessionHas('success');
        $this->post(route('admin.refunds.approve', $refunds[1]))->assertStatus(422);
        $this->assertSame('approved', $refunds[0]->fresh()->status);
        $this->assertSame('pending', $refunds[1]->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
    }

    public function test_legacy_approved_refund_above_paid_amount_cannot_be_marked_settled(): void
    {
        $ticket = $this->paidTicket();
        $manager = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        CashierShift::create(['cashier_id' => $manager->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $refund = \App\Models\RefundRequest::create(['ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id, 'amount' => '90000.00',
            'status' => 'approved', 'reason' => 'Dữ liệu cũ cần đối soát', 'approved_at' => now()]);

        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($staff)->post(route('admin.refunds.settle', $refund))->assertSessionHasErrors('refund');
        $this->assertSame('approved', $refund->fresh()->status);
    }

    public function test_settlement_migration_cannot_be_rolled_back_after_money_was_recorded(): void
    {
        $ticket = $this->paidTicket();
        \App\Models\RefundRequest::create(['ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id, 'amount' => '80000.00',
            'status' => 'succeeded', 'reason' => 'Đã chi tiền', 'approved_at' => now(),
            'settled_at' => now()]);

        $migration = require database_path('migrations/2026_12_04_000000_add_refund_settlement_evidence.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Không thể rollback chứng cứ hoàn tiền đã chi');
        $migration->down();
    }

    public function test_paid_ticket_refund_requires_reason_and_approval_and_preserves_original_payment(): void
    {
        $ticket = $this->paidTicket();
        $cinemaId = $ticket->showtime->room->cinema_id;
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinemaId,
            'admin_permissions' => ['dashboard.view', 'tickets.manage']]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemaId]);

        $this->actingAs($staff)->post(route('admin.tickets.status', $ticket), ['status' => 'cancelled'])
            ->assertSessionHasErrors('reason');
        $this->post(route('admin.tickets.status', $ticket), ['status' => 'cancelled', 'reason' => 'Khách yêu cầu đổi lịch'])
            ->assertSessionHas('success');
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
        $request = $ticket->refundRequests()->firstOrFail();
        $this->assertSame('pending', $request->status);
        $this->assertEquals(80000, $request->amount);
        $this->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Chờ duyệt hoàn tiền')->assertDontSee('Duyệt hoàn tiền');
        $this->post(route('admin.refunds.approve', $request))->assertForbidden();
        $this->actingAs($manager)->get(route('admin.tickets.show', $ticket))->assertOk()
            ->assertSee('Duyệt hoàn tiền');
        $this->post(route('admin.refunds.approve', $request))->assertSessionHas('success');
        $this->assertSame('cancelled', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame($manager->id, $request->fresh()->approved_by);
        $this->post(route('admin.refunds.settle', $request))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.refunds.settle', $request))->assertSessionHasErrors('shift');
        $shift = CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinemaId,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $this->assertEquals(100000, $shift->expectedCash());
        $this->post(route('admin.refunds.settle', $request), ['cash_handed_over' => '1'])
            ->assertSessionHas('success');
        $this->assertEquals(20000, $shift->fresh()->expectedCash());
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 20000])
            ->assertSessionHas('success');
        $this->assertEquals(0, CashierShift::firstOrFail()->variance);
        $this->actingAs($manager)->post(route('admin.refunds.approve', $request))->assertSessionHasErrors('refund');
    }

    public function test_expired_ticket_cannot_request_refund_and_is_not_refunded_automatically(): void
    {
        $ticket = $this->paidTicket();
        $ticket->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.tickets.show', $ticket))->assertOk();
        $this->assertSame('no_show', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
        $this->post(route('admin.tickets.status', $ticket), ['status' => 'cancelled', 'reason' => 'Khách đến muộn'])
            ->assertSessionHasErrors('status');
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_refund_reverses_member_stars_once_and_records_debt_when_stars_were_spent(): void
    {
        $ticket = $this->paidTicket();
        $member = User::factory()->create(['role' => 'customer']);
        $member->forceFill(['points' => 20, 'tier_points' => 80, 'total_spent' => 80000])->save();
        $ticket->update(['user_id' => $member->id]);
        Invoice::create(['user_id' => $member->id, 'ticket_id' => $ticket->id,
            'total_amount' => 80000, 'invoice_code' => 'REFUND-MEMBER-1', 'points_earned' => 80]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($member)->get(route('customer.membership'))
            ->assertOk()->assertViewHas('summary', fn ($summary) => $summary['eligible_spend_cents'] === 8000000)
            ->assertSeeText('80.000 đ');
        $this->actingAs($admin)->post(route('admin.tickets.status', $ticket),
            ['status' => 'cancelled', 'reason' => 'Khách yêu cầu hoàn trước giờ chiếu'])->assertSessionHas('success');
        $refund = $ticket->refundRequests()->firstOrFail();
        CashierShift::create(['cashier_id' => $admin->id, 'cinema_id' => $ticket->showtime->room->cinema_id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');

        $this->assertSame(0, $member->fresh()->points);
        $this->assertSame(0, $member->fresh()->tier_points);
        $this->assertSame(60, (int) $member->fresh()->points_debt);
        $this->assertEquals(0, $member->fresh()->total_spent);
        $this->assertSame(80, (int) $refund->fresh()->points_reversed);
        $this->assertSame(80, (int) $refund->fresh()->tier_points_reversed);
        $this->assertDatabaseHas('membership_transactions', ['user_id' => $member->id,
            'refund_request_id' => $refund->id, 'points' => -20, 'balance_after' => 0]);
        $this->actingAs($member)->get(route('customer.membership'))
            ->assertOk()->assertViewHas('summary', fn ($summary) => $summary['eligible_spend_cents'] === 0)
            ->assertSeeText('0 đ');
        $this->actingAs($admin);
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHasErrors('refund');
        $this->assertSame(60, (int) $member->fresh()->points_debt);
        $next = Invoice::create(['user_id' => $member->id, 'ticket_id' => $ticket->id, 'total_amount' => 50000,
            'invoice_code' => 'REFUND-MEMBER-2']);
        app(MembershipService::class)->award($next);
        $this->assertSame(0, $member->fresh()->points);
        $this->assertSame(50, $member->fresh()->tier_points);
        $this->assertSame(10, (int) $member->fresh()->points_debt);
        $this->assertSame(50, (int) $next->fresh()->points_earned);
        $this->assertSame(50, (int) $next->fresh()->tier_points_earned);
        $after = Invoice::create(['user_id' => $member->id, 'ticket_id' => $ticket->id, 'total_amount' => 20000,
            'invoice_code' => 'REFUND-MEMBER-3']);
        app(MembershipService::class)->award($after);
        $this->assertSame(10, $member->fresh()->points);
        $this->assertSame(70, $member->fresh()->tier_points);
        $this->assertSame(0, (int) $member->fresh()->points_debt);
    }

    public function test_partial_refund_uses_the_earning_rate_saved_at_purchase(): void
    {
        $ticket = $this->paidTicket();
        $member = User::factory()->create(['role' => 'customer']);
        $ticket->update(['user_id' => $member->id]);
        $invoice = Invoice::create(['user_id' => $member->id, 'ticket_id' => $ticket->id,
            'total_amount' => '80000.00', 'invoice_code' => 'REFUND-RATE-SNAPSHOT']);
        $membership = app(MembershipService::class);
        $membership->award($invoice);
        $this->assertSame(1000, (int) $invoice->fresh()->membership_earn_unit);

        MembershipSetting::current()->update(['earn_unit' => 2000]);
        $membership->refresh();
        $admin = User::factory()->create(['role' => 'admin']);
        $refund = RefundRequest::create(['ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'amount' => '40000.00', 'status' => 'approved', 'reason' => 'Hoàn một phần']);

        DB::transaction(fn () => $membership->reverseForRefund($refund, $admin));

        $this->assertSame(40, $member->fresh()->points);
        $this->assertSame(40, $member->fresh()->tier_points);
        $this->assertSame(40, $refund->fresh()->points_reversed);
        $this->assertSame(40, $refund->fresh()->tier_points_reversed);
    }
}
