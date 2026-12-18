<?php

namespace Tests\Feature;

use App\Models\{CashierShift, CashierShiftAssignment, Cinema, FoodItem, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashierShiftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
    }

    public function test_shift_page_stays_available_when_legacy_refunds_lack_settlement_columns(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp schema cũ', 'address' => 'A', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        CashierShift::create(['cashier_id' => $cashier->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        Schema::table('refund_requests', function ($table) {
            $table->dropIndex(['settled_at']);
            $table->dropColumn('settled_at');
        });

        $this->actingAs($cashier)->get(route('admin.cashier-shifts.index'))
            ->assertOk()->assertSee('100.000')->assertSee('Chứng từ hoàn tiền chưa được cập nhật');
    }

    public function test_legacy_shift_with_unverified_paid_refund_cannot_be_closed(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp hoàn tiền cũ', 'address' => 'A', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $shift = CashierShift::create(['cashier_id' => $cashier->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đối soát', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(3),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'cancelled', 'booked_at' => now()]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000,
            'method' => 'cash', 'status' => 'paid']);
        Schema::table('refund_requests', function ($table) {
            $table->dropIndex(['settled_at']);
            $table->dropColumn('settled_at');
        });
        RefundRequest::create(['ticket_id' => $ticket->id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
            'amount' => 80000, 'status' => 'succeeded', 'reason' => 'Dữ liệu cũ']);

        $this->actingAs($cashier)->get(route('admin.cashier-shifts.index'))
            ->assertOk()->assertSee('100.000');
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 100000])
            ->assertSessionHasErrors('shift');
        $this->assertNull($shift->fresh()->closed_at);
    }

    public function test_shift_with_successful_refund_missing_evidence_cannot_be_closed_even_after_schema_upgrade(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp chứng từ thiếu', 'address' => 'A', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $shift = CashierShift::create(['cashier_id' => $cashier->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim chứng từ', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(3),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'cancelled', 'booked_at' => now()]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000,
            'method' => 'cash', 'status' => 'paid']);
        RefundRequest::create(['ticket_id' => $ticket->id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
            'amount' => 80000, 'status' => 'succeeded', 'reason' => 'Thiếu chứng từ']);

        $this->actingAs($cashier)->get(route('admin.cashier-shifts.index'))
            ->assertOk()->assertSee('1 khoản hoàn thiếu chứng từ');
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 100000])
            ->assertSessionHasErrors('shift');
        $this->assertNull($shift->fresh()->closed_at);
    }

    public function test_opening_cash_zero_is_a_placeholder_and_leading_zero_is_rejected_with_notification(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp nhập tiền đầu ca', 'address' => '1 Test', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $assignment = CashierShiftAssignment::create(['cinema_id' => $cinema->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '22:00']);
        $this->actingAs($cashier);

        $this->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('name="opening_cash" type="text" inputmode="numeric" placeholder="0"', false)
            ->assertDontSee('name="opening_cash" type="text" inputmode="numeric" placeholder="0" value="0"', false);

        foreach (['00', '0100000'] as $amount) {
            $this->post(route('admin.cashier-shifts.join'), ['assignment_id' => $assignment->id, 'opening_cash' => $amount])
                ->assertSessionHasErrors('opening_cash', 'Nhập giá tiền đầu ca thất bại: giá trị không được bắt đầu bằng số 0.');
            $this->assertDatabaseCount('cashier_shifts', 0);
        }
        $this->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Nhập giá tiền đầu ca thất bại: giá trị không được bắt đầu bằng số 0.');

        $this->post(route('admin.cashier-shifts.join'), ['assignment_id' => $assignment->id, 'opening_cash' => '0'])->assertSessionHas('success');
        $this->assertEquals(0, CashierShift::firstOrFail()->opening_cash);
    }

    public function test_cash_sale_requires_open_shift_and_close_reconciles_net_cash_and_variance(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp thu ngân', 'address' => '1 Test', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $assignment = CashierShiftAssignment::create(['cinema_id' => $cinema->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '22:00']);
        $product = FoodItem::create(['name' => 'Bắp ca', 'price' => 35000, 'status' => 'available']);
        $sale = ['sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1], 'cash_received' => 50000];
        $this->actingAs($cashier)->post(route('admin.food-orders.store'), $sale)->assertSessionHasErrors('shift');
        $this->assertDatabaseCount('orders', 0);

        $this->post(route('admin.cashier-shifts.join'),
            ['assignment_id' => $assignment->id, 'opening_cash' => 100000])->assertRedirect();
        $shift = CashierShift::firstOrFail();
        $this->assertSame($cashier->id, $shift->cashier_id);
        $this->post(route('admin.food-orders.store'), $sale)->assertRedirect();
        $this->assertSame($shift->id, Order::firstOrFail()->cashier_shift_id);
        $this->assertEquals(35000, Order::firstOrFail()->total_amount);
        $this->get(route('admin.cashier-shifts.index'))->assertOk()->assertSee('135.000');

        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 130000])
            ->assertSessionHasErrors('explanation');
        $this->post(route('admin.cashier-shifts.close', $shift),
            ['closing_cash' => 130000, 'explanation' => 'Thiếu 5.000 đ khi kiểm kê'])->assertSessionHas('success');
        $this->assertEquals(135000, $shift->fresh()->expected_cash);
        $this->assertEquals(-5000, $shift->fresh()->variance);
        $this->assertNull($shift->fresh()->active_claim);
        $this->post(route('admin.food-orders.store'), [
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1], 'cash_received' => 50000,
        ])->assertSessionHasErrors('shift');
    }

    public function test_fractional_cash_orders_are_reconciled_in_integer_cents(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp tiền lẻ', 'address' => '1 Test', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $shift = CashierShift::create(['cashier_id' => $cashier->id, 'cinema_id' => $cinema->id,
            'opening_cash' => '100000.00', 'opened_at' => now()]);
        foreach (['0.10', '0.20', '0.30'] as $amount) {
            $order = Order::create(['cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
                'source' => 'counter', 'status' => 'paid', 'total_amount' => $amount]);
            Payment::create(['order_id' => $order->id, 'amount' => $amount,
                'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        }

        $this->assertSame(10000060, $shift->expectedCashCents());
        $this->actingAs($cashier)->post(route('admin.cashier-shifts.close', $shift),
            ['closing_cash' => 100000, 'explanation' => 'Thiếu sáu mươi xu'])
            ->assertSessionHas('success');
        $this->assertSame('100000.60', $shift->fresh()->expected_cash);
        $this->assertSame('-0.60', $shift->fresh()->variance);
    }

    public function test_shift_separates_cash_and_transfer_receipts_and_refunds(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp đối soát hai phương thức', 'address' => 'A', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $shift = CashierShift::create(['cashier_id' => $cashier->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $order = Order::create(['cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 55000]);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng đối soát', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đối soát tiền', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(3),
            'base_price' => 35000, 'status' => 'active']);

        foreach ([['cash', 35000, 5000], ['bank_transfer', 20000, 4000]] as $index => [$method, $paid, $refunded]) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $index + 1]);
            $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
                'seat_id' => $seat->id, 'price' => $paid, 'status' => 'cancelled', 'booked_at' => now()]);
            $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'amount' => $paid, 'method' => $method, 'status' => 'paid', 'paid_at' => now()]);
            RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
                'cashier_shift_id' => $shift->id, 'amount' => $refunded,
                'status' => 'succeeded', 'reason' => 'Đối soát hoàn tiền',
                'settled_at' => now(), 'settled_by' => $cashier->id,
                'settlement_reference' => 'REF-'.$method]);
        }

        $this->assertSame(13000000, $shift->expectedCashCents());
        $this->actingAs($cashier)->get(route('admin.cashier-shifts.index'))
            ->assertOk()->assertSee('Tiền mặt đã thu')->assertSee('35.000')
            ->assertSee('Thu qua ngân hàng')->assertSee('20.000')
            ->assertSee('Hoàn tiền mặt')->assertSee('5.000')
            ->assertSee('Hoàn qua ngân hàng')->assertSee('4.000')
            ->assertSee('130.000');
    }

    public function test_reassigned_cashier_cannot_view_the_previous_cinemas_open_shift(): void
    {
        $previousCinema = Cinema::create(['name' => 'Rạp cũ bảo mật', 'address' => '1 Test', 'city' => 'HCM']);
        $currentCinema = Cinema::create(['name' => 'Rạp mới', 'address' => '2 Test', 'city' => 'HCM']);
        $cashier = User::factory()->create(['role' => 'staff', 'cinema_id' => $previousCinema->id]);
        $shift = CashierShift::create([
            'cashier_id' => $cashier->id, 'cinema_id' => $previousCinema->id,
            'opening_cash' => 987654, 'opened_at' => now(),
        ]);
        $cashier->update(['cinema_id' => $currentCinema->id]);

        $this->actingAs($cashier)->get(route('admin.cashier-shifts.index'))
            ->assertOk()
            ->assertViewHas('active', fn ($active) => $active === null)
            ->assertSee('Liên hệ quản trị viên để đóng ca cũ')
            ->assertDontSee('Rạp cũ bảo mật')
            ->assertDontSee('987.654');
        foreach (['admin.tickets.create', 'admin.food-orders.create'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertViewHas('activeShift', fn ($activeShift) => $activeShift === null)
                ->assertSee('Liên hệ quản trị viên để đóng ca cũ')
                ->assertDontSee('Rạp cũ bảo mật');
        }
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 987654])->assertForbidden();
        $assignment = CashierShiftAssignment::create(['cinema_id' => $currentCinema->id,
            'shift_date' => now()->toDateString(), 'start_time' => '08:00', 'end_time' => '22:00']);
        $this->post(route('admin.cashier-shifts.join'), ['assignment_id' => $assignment->id,
            'opening_cash' => 0])->assertSessionHasErrors('shift');
    }

    public function test_manager_can_open_a_live_shift_report_and_close_it_without_joining_the_shift(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp ca trực', 'address' => '1 Test', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp ngoài phạm vi', 'address' => '2 Test', 'city' => 'HCM']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $remoteManager = User::factory()->create(['role' => 'manager', 'cinema_id' => $other->id]);
        $shift = CashierShift::create(['cashier_id' => $staff->id,
            'cinema_id' => $cinema->id, 'opening_cash' => 100000, 'opened_at' => now()]);

        $this->actingAs($manager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertSee('Ca đang hoạt động')
            ->assertSee(route('admin.cashier-shifts.show', $shift))->assertSee('Vào ca');
        $this->get(route('admin.cashier-shifts.show', $shift))->assertOk()
            ->assertSee('CA ĐANG MỞ')->assertSee('Đóng ca và đối soát');
        $this->post(route('admin.cashier-shifts.close', $shift), ['closing_cash' => 100000])
            ->assertSessionHas('success');
        $this->assertSame($manager->id, $shift->fresh()->closed_by);
        $this->get(route('admin.cashier-shifts.show', $shift))->assertOk()
            ->assertSee('CA ĐÃ ĐÓNG')->assertDontSee('Đóng ca và đối soát');

        $this->actingAs($remoteManager)->get(route('admin.cashier-shifts.index'))->assertOk()
            ->assertDontSee(route('admin.cashier-shifts.show', $shift));
        $this->get(route('admin.cashier-shifts.show', $shift))->assertForbidden();
        $this->actingAs($staff)->get(route('admin.cashier-shifts.show', $shift))->assertForbidden();
    }

    public function test_manager_can_record_and_review_bank_refund_reference_for_an_order_sold_in_shift(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp hoàn ngân hàng', 'address' => '1 Test', 'city' => 'HCM']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        $shift = CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 100000, 'opened_at' => now()]);
        $order = Order::create(['cinema_id' => $cinema->id, 'cashier_shift_id' => $shift->id,
            'source' => 'counter', 'status' => 'paid', 'total_amount' => 80000]);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng hoàn tiền', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim hoàn tiền', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(3),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'cancelled', 'booked_at' => now()]);
        $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 80000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $refund = RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $payment->id, 'cinema_id' => $cinema->id, 'amount' => 80000,
            'status' => 'approved', 'reason' => 'Khách yêu cầu hoàn tiền', 'approved_at' => now()]);

        $this->actingAs($manager)->get(route('admin.cashier-shifts.show', $shift))
            ->assertOk()->assertSee($refund->referenceCode())
            ->assertSee('Mã giao dịch hoàn do ngân hàng cung cấp')
            ->assertSee(route('admin.refunds.settle', $refund));
        $this->post(route('admin.refunds.settle', $refund),
            ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'BANK-REF-SHIFT-123'])->assertSessionHas('success');
        $this->get(route('admin.cashier-shifts.show', $shift))->assertOk()
            ->assertSee('BANK-REF-SHIFT-123');
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->assertNull($refund->fresh()->cashier_shift_id);
        $this->assertSame(10000000, $shift->expectedCashCents());
    }
}
