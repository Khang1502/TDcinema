<?php

namespace Tests\Feature;

use App\Models\{CashierShift, Cinema, FoodFulfillment, FoodItem, FoodOrder, Invoice, MembershipTransaction, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use App\Services\{MembershipService, PaymentAllocationService, RevenueReportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class FoodRefundWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function paidFoodOrder(): FoodOrder
    {
        $cinema = Cinema::create(['name' => 'Rạp hoàn đồ', 'address' => '1 Test', 'city' => 'HCM']);
        $sale = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 70000]);
        $seller = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $food = FoodOrder::create(['order_id' => $sale->id, 'sold_by' => $seller->id,
            'total_price' => 70000, 'status' => 'completed']);
        $product = FoodItem::create(['name' => 'Combo hoàn', 'price' => 70000, 'status' => 'available']);
        $food->items()->create(['food_item_id' => $product->id, 'quantity' => 1,
            'fulfilled_quantity' => 0, 'price' => 70000, 'product_name' => 'Combo hoàn']);
        Payment::create(['order_id' => $sale->id, 'food_order_id' => $food->id,
            'amount' => 70000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);

        return $food;
    }

    public function test_fully_undelivered_food_can_be_requested_approved_and_settled_with_evidence(): void
    {
        $food = $this->paidFoodOrder();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Khách hủy trước khi nhận đồ'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->assertNull($refund->ticket_id);
        $this->assertSame('pending', $refund->status);
        $this->assertEquals(70000, $refund->amount);
        $this->assertSame('completed', $food->fresh()->status);
        $filters = ['from' => today()->toDateString(), 'to' => today()->toDateString(),
            'movie_id' => null, 'cinema_id' => $food->order->cinema_id];
        $this->assertEquals(70000, app(RevenueReportService::class)->build($filters)['summary']['food_revenue']);
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertSame('cancelled', $food->fresh()->status);
        $this->assertSame('paid', $food->paidPayment->fresh()->status);
        $this->assertEquals(70000, app(RevenueReportService::class)->build($filters)['summary']['food_revenue']);
        $this->post(route('admin.food-refunds.settle', $refund))->assertSessionHasErrors('settlement_reference');
        $this->post(route('admin.food-refunds.settle', $refund),
            ['settlement_reference' => 'BANK-FOOD-123'])->assertSessionHas('success');
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->assertSame('BANK-FOOD-123', $refund->fresh()->settlement_reference);
        $this->assertNull($food->fresh()->fulfilled_at);
        $this->assertDatabaseCount('food_fulfillments', 0);
        $this->get(route('admin.payments.index'))->assertOk()
            ->assertViewHas('summary', fn ($paymentSummary) => (float) $paymentSummary->refunded_amount === 70000.0
                && (int) $paymentSummary->refunded_count === 1);
        $this->get(route('admin.payments.show', $food->paidPayment))->assertOk()
            ->assertSee('BANK-FOOD-123');
        $summary = app(RevenueReportService::class)->build($filters)['summary'];
        $this->assertEquals(70000, $summary['food_refunded']);
        $this->assertEquals(0, $summary['food_revenue']);
        $this->assertEquals(0, $summary['total_revenue']);
        $this->get(route('admin.reports.index', ['from' => today()->toDateString(),
            'to' => today()->toDateString()]))->assertOk()->assertSee('Tiền bắp nước đã hoàn');
        $export = $this->get(route('admin.reports.export', ['from' => today()->toDateString(),
            'to' => today()->toDateString()]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($export->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('Tiền bắp nước đã hoàn', $sheet);
        $this->post(route('admin.food-refunds.settle', $refund),
            ['settlement_reference' => 'BANK-FOOD-123'])->assertSessionHasErrors('refund');
    }

    public function test_documented_mixed_capture_can_refund_only_undelivered_food_share(): void
    {
        $food = $this->paidFoodOrder();
        $cinema = $food->order->cinema;
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng hoàn đồ', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim và combo', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addHours(3), 'end_time' => now()->addHours(5),
            'base_price' => 50000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['order_id' => $food->order_id,
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 50000, 'status' => 'confirmed', 'booked_at' => now()]);
        $food->update(['ticket_id' => $ticket->id]);
        $food->order->update(['total_amount' => 120000]);
        $payment = $food->paidPayment;
        $payment->update(['ticket_id' => $ticket->id,
            'food_order_id' => null, 'amount' => 120000]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '50000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '70000.00'],
        ], $manager, 'ARCHIVE-FOOD-1', 'Sao kê gộp vé và combo rõ phần');

        $this->actingAs($manager)->get(route('admin.food-orders.show', $food))
            ->assertOk()->assertSee('Gửi yêu cầu hoàn bắp nước');
        $this->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Khách không nhận combo'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->assertEquals(70000, $refund->amount);
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
        $this->post(route('admin.food-refunds.settle', $refund),
            ['settlement_reference' => 'BANK-FOOD-SHARE'])->assertSessionHas('success');
        $this->assertSame('succeeded', $refund->fresh()->status);
        $this->assertSame('cancelled', $food->fresh()->status);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_partially_delivered_food_cannot_start_automatic_refund(): void
    {
        $food = $this->paidFoodOrder();
        $item = $food->items()->firstOrFail();
        $item->update(['fulfilled_quantity' => 1, 'fulfilled_at' => now()]);
        FoodFulfillment::create(['order_id' => $food->order_id, 'food_order_id' => $food->id,
            'food_order_item_id' => $item->id, 'quantity' => 1, 'mode' => 'selected',
            'cinema_id' => $food->order->cinema_id, 'fulfilled_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.food-orders.refund-request', $food),
                ['reason' => 'Khách yêu cầu hoàn sau khi nhận một phần'])
            ->assertSessionHasErrors('refund');
        $this->assertDatabaseCount('refund_requests', 0);
        $this->assertSame('completed', $food->fresh()->status);
    }

    public function test_food_refund_rejects_another_cinemas_manager(): void
    {
        $food = $this->paidFoodOrder();
        $remote = Cinema::create(['name' => 'Rạp khác', 'address' => '2 Test', 'city' => 'HCM']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $remote->id]);

        $this->actingAs($manager)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Sai rạp'])->assertForbidden();
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_approval_rechecks_delivery_that_happened_after_the_request(): void
    {
        $food = $this->paidFoodOrder();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Khách yêu cầu hủy'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->post(route('admin.food-orders.items.fulfill', [$food, $food->items()->firstOrFail()]),
            ['quantity' => 1])->assertSessionHas('success');

        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHasErrors('refund');
        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('completed', $food->fresh()->status);
        $this->assertSame('paid', $food->paidPayment->fresh()->status);
        $this->assertDatabaseCount('food_fulfillments', 1);
    }

    public function test_cash_food_refund_requires_own_open_shift_and_reconciles_expected_cash(): void
    {
        $food = $this->paidFoodOrder();
        $food->paidPayment->update(['method' => 'cash']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $food->order->cinema_id]);
        $this->actingAs($manager)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Khách trả lại đồ chưa nhận'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
        $this->post(route('admin.food-refunds.settle', $refund),
            ['settlement_reference' => 'CASH-FOOD-1'])->assertSessionHasErrors('shift');
        $this->assertSame('approved', $refund->fresh()->status);

        $shift = CashierShift::create(['cashier_id' => $manager->id,
            'cinema_id' => $food->order->cinema_id, 'opening_cash' => 100000,
            'opened_at' => now()]);
        $food->order->update(['cashier_shift_id' => $shift->id]);
        $this->post(route('admin.food-refunds.settle', $refund),
            ['settlement_reference' => 'CASH-FOOD-1'])->assertSessionHas('success');
        $this->assertSame($shift->id, $refund->fresh()->cashier_shift_id);
        $this->assertSame(10000000, $shift->expectedCashCents());
    }

    public function test_food_only_refund_reverses_member_stars_and_tier_points_once(): void
    {
        $food = $this->paidFoodOrder();
        $member = User::factory()->create(['role' => 'customer']);
        $food->order->update(['user_id' => $member->id]);
        $invoice = Invoice::create(['order_id' => $food->order_id, 'user_id' => $member->id,
            'total_amount' => 70000, 'invoice_code' => 'FOOD-MEMBER-REFUND']);
        app(MembershipService::class)->award($invoice);
        $this->assertSame(70, (int) $member->fresh()->points);
        $this->assertSame(70, (int) $member->fresh()->tier_points);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Hoàn combo chưa giao'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
        $this->assertSame(0, (int) $member->fresh()->points);
        $this->assertSame(0, (int) $member->fresh()->tier_points);
        $this->assertEquals(0, $member->fresh()->total_spent);
        $this->assertSame(70, (int) $refund->fresh()->points_reversed);
        $this->assertSame(70, (int) $refund->fresh()->tier_points_reversed);
        $this->assertSame(1, MembershipTransaction::where('refund_request_id', $refund->id)->count());
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHasErrors('refund');
        $this->assertSame(1, MembershipTransaction::where('refund_request_id', $refund->id)->count());
    }

    public function test_staff_and_ticket_refund_routes_cannot_approve_a_food_refund(): void
    {
        $food = $this->paidFoodOrder();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Đơn chưa giao cần hoàn'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $food->order->cinema_id]);
        $this->actingAs($staff)->post(route('admin.food-refunds.approve', $refund))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.refunds.approve', $refund))->assertUnprocessable();
        $this->assertSame('pending', $refund->fresh()->status);

        $other = Cinema::create(['name' => 'Rạp không được hoàn', 'address' => '2 Test', 'city' => 'HCM']);
        $remote = User::factory()->create(['role' => 'manager', 'cinema_id' => $other->id]);
        $this->actingAs($remote)->post(route('admin.food-refunds.approve', $refund))->assertForbidden();
        $this->assertSame('pending', $refund->fresh()->status);
    }
}
