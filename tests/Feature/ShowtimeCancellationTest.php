<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, ShowtimeCancellationIssue, Ticket, User};
use App\Services\MovieScheduleService;
use App\Services\ShowtimeCancellationService;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowtimeCancellationTest extends TestCase
{
    use RefreshDatabase;

    private function booking(string $movieStatus = 'now_showing'): Ticket
    {
        $cinema = Cinema::create(['name' => 'Rạp hủy suất', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim hủy suất', 'duration' => 100, 'status' => $movieStatus]);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $order = Order::create(['cinema_id' => $cinema->id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => 80000]);
        $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed',
            'booked_at' => now(), 'user_id' => User::factory()->create()->id]);
        Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 80000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);

        return $ticket;
    }

    public function test_destroy_booked_showtime_creates_one_pending_refund_and_repeated_cancel_is_idempotent(): void
    {
        $ticket = $this->booking();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->delete(route('admin.showtimes.destroy', $ticket->showtime))
            ->assertRedirect(route('admin.showtimes.index'));

        $this->assertSame('cancelled', $ticket->showtime->fresh()->status);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id, 'status' => 'pending', 'amount' => 80000]);
        $this->get(route('admin.showtimes.index'))->assertOk()
            ->assertSee('Yêu cầu hoàn vé do hủy suất đang chờ xử lý')
            ->assertSee(route('admin.tickets.show', $ticket));

        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, $admin->id, 'Hủy lại');
        $this->assertDatabaseCount('refund_requests', 1);
    }

    public function test_schedule_closure_creates_refund_obligation_for_paid_ticket(): void
    {
        $ticket = $this->booking('upcoming');
        app(MovieScheduleService::class)->removeUpcoming();
        $this->assertSame('cancelled', $ticket->showtime->fresh()->status);
        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $ticket->id, 'status' => 'pending']);
    }

    public function test_admin_status_update_creates_refund_and_can_approve_after_scheduled_start(): void
    {
        $ticket = $this->booking();
        $showtime = $ticket->showtime;
        $admin = User::factory()->create(['role' => 'admin']);
        $data = ['movie_id' => $showtime->movie_id, 'room_id' => $showtime->room_id,
            'start_time' => $showtime->start_time->format('Y-m-d\TH:i'),
            'end_time' => $showtime->end_time->format('Y-m-d\TH:i'),
            'base_price' => 80000, 'status' => 'cancelled'];

        $this->actingAs($admin)->put(route('admin.showtimes.update', $showtime), $data)
            ->assertRedirect(route('admin.showtimes.index'));
        $refund = $ticket->refundRequests()->firstOrFail();
        $this->assertSame('showtime_cancelled', $refund->cause);
        $this->travelTo($showtime->start_time->copy()->addMinutes(10));
        $this->post(route('admin.refunds.approve', $refund))->assertSessionHas('success');
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertSame('cancelled', $ticket->fresh()->status);
        $this->assertSame('paid', $ticket->payment->fresh()->status);
    }

    public function test_existing_pending_refund_remains_approvable_after_showtime_is_cancelled(): void
    {
        $ticket = $this->booking();
        $refund = RefundRequest::create(['order_id' => $ticket->order_id,
            'ticket_id' => $ticket->id, 'payment_id' => $ticket->payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Khách yêu cầu đổi lịch']);
        $admin = User::factory()->create(['role' => 'admin']);

        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, $admin->id, 'Hủy suất');
        $this->assertSame('showtime_cancelled', $refund->fresh()->cause);
        $this->assertDatabaseCount('refund_requests', 1);
        $this->travelTo($ticket->showtime->start_time->copy()->addMinutes(10));
        $this->actingAs($admin)->post(route('admin.refunds.approve', $refund))
            ->assertSessionHas('success');
    }

    public function test_ordinary_customer_refund_cannot_be_approved_after_showtime_starts(): void
    {
        $ticket = $this->booking();
        $refund = RefundRequest::create(['order_id' => $ticket->order_id,
            'ticket_id' => $ticket->id, 'payment_id' => $ticket->payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id,
            'amount' => 80000, 'status' => 'pending', 'reason' => 'Khách đổi ý']);
        $this->travelTo($ticket->showtime->start_time->copy()->addMinutes(10));

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.refunds.approve', $refund))->assertSessionHasErrors('refund');
        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('confirmed', $ticket->fresh()->status);
    }

    public function test_cancelled_booked_showtime_cannot_reopen_with_refund_obligations(): void
    {
        $ticket = $this->booking();
        $admin = User::factory()->create(['role' => 'admin']);
        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, $admin->id, 'Hủy suất');
        $showtime = $ticket->showtime->fresh();
        $data = ['movie_id' => $showtime->movie_id, 'room_id' => $showtime->room_id,
            'start_time' => $showtime->start_time->format('Y-m-d\TH:i'),
            'end_time' => $showtime->end_time->format('Y-m-d\TH:i'),
            'base_price' => 80000, 'status' => 'active'];

        $this->actingAs($admin)->put(route('admin.showtimes.update', $showtime), $data)
            ->assertSessionHasErrors('showtime');
        $this->assertSame('cancelled', $showtime->fresh()->status);
    }

    public function test_mixed_food_capture_creates_review_issue_instead_of_unsafe_refund(): void
    {
        $ticket = $this->booking();
        $ticket->payment->update(['amount' => 120000]);
        $ticket->order->update(['total_amount' => 120000]);
        FoodOrder::create(['order_id' => $ticket->order_id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);

        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, null, 'Hủy vì sự cố');

        $this->assertDatabaseCount('refund_requests', 0);
        $this->assertDatabaseHas('showtime_cancellation_issues', [
            'showtime_id' => $ticket->showtime_id, 'ticket_id' => $ticket->id,
            'kind' => 'ticket_refund', 'status' => 'open',
        ]);
        $this->assertDatabaseHas('showtime_cancellation_issues', [
            'showtime_id' => $ticket->showtime_id, 'ticket_id' => $ticket->id,
            'kind' => 'food_refund', 'status' => 'open',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.showtimes.index'))
            ->assertOk()->assertSee('Ngoại lệ hủy suất cần đối soát')
            ->assertSee(route('admin.tickets.show', $ticket));
    }

    public function test_documented_mixed_capture_creates_ticket_share_refund_and_food_review_issue(): void
    {
        $ticket = $this->booking();
        $ticket->payment->update(['amount' => 120000]);
        $ticket->order->update(['total_amount' => 120000]);
        $food = FoodOrder::create(['order_id' => $ticket->order_id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($ticket->payment->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '40000.00'],
        ], $admin, 'ARCHIVE-SHOW-1', 'Sao kê chia vé và combo rõ ràng');

        $result = app(ShowtimeCancellationService::class)->cancel(
            $ticket->showtime_id, $admin->id, 'Hủy vì sự cố');

        $this->assertSame(1, $result['pending_refunds']);
        $this->assertDatabaseHas('refund_requests', ['ticket_id' => $ticket->id,
            'payment_id' => $ticket->payment->id, 'amount' => 80000,
            'status' => 'pending', 'cause' => 'showtime_cancelled']);
        $this->assertDatabaseMissing('showtime_cancellation_issues', [
            'ticket_id' => $ticket->id, 'kind' => 'ticket_refund']);
        $this->assertDatabaseHas('showtime_cancellation_issues', [
            'ticket_id' => $ticket->id, 'kind' => 'food_refund', 'status' => 'open']);
    }

    public function test_documented_two_seat_capture_creates_two_separate_refund_obligations(): void
    {
        $first = $this->booking();
        $seat = Seat::create(['room_id' => $first->showtime->room_id,
            'seat_row' => 'A', 'seat_number' => 2]);
        $second = Ticket::create(['order_id' => $first->order_id,
            'showtime_id' => $first->showtime_id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $first->order->update(['total_amount' => 120000]);
        $first->payment->update(['amount' => 120000]);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($first->payment->id, [
            ['kind' => 'ticket', 'target_id' => $first->id, 'amount' => '60000.00'],
            ['kind' => 'ticket', 'target_id' => $second->id, 'amount' => '60000.00'],
        ], $admin, 'ARCHIVE-SHOW-SEATS', 'Sao kê chia hai ghế của suất hủy');

        $result = app(ShowtimeCancellationService::class)->cancel(
            $first->showtime_id, $admin->id, 'Hủy suất có hai ghế');

        $this->assertSame(2, $result['pending_refunds']);
        $this->assertSame(0, $result['issues']);
        foreach ([$first, $second] as $ticket) {
            $this->assertDatabaseHas('refund_requests', ['ticket_id' => $ticket->id,
                'payment_id' => $first->payment->id, 'amount' => 60000,
                'status' => 'pending', 'cause' => 'showtime_cancelled']);
        }
        $this->assertDatabaseCount('refund_requests', 2);
    }

    public function test_food_cancellation_issue_stays_open_until_food_refund_is_paid(): void
    {
        $ticket = $this->booking();
        $food = FoodOrder::create(['order_id' => $ticket->order_id, 'ticket_id' => $ticket->id,
            'total_price' => 20000, 'status' => 'completed']);
        $product = FoodItem::create(['name' => 'Combo hoàn sau hủy suất',
            'price' => 20000, 'status' => 'available']);
        $food->items()->create(['food_item_id' => $product->id, 'quantity' => 1,
            'fulfilled_quantity' => 0, 'price' => 20000, 'product_name' => 'Combo hoàn']);
        Payment::create(['order_id' => $ticket->order_id, 'food_order_id' => $food->id,
            'amount' => 20000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $ticket->order->update(['total_amount' => 100000]);
        $admin = User::factory()->create(['role' => 'admin']);

        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, $admin->id, 'Rạp hủy suất');
        $issue = ShowtimeCancellationIssue::where('ticket_id', $ticket->id)
            ->where('kind', 'food_refund')->firstOrFail();
        $this->assertSame('open', $issue->status);
        $this->actingAs($admin)->post(route('admin.food-orders.refund-request', $food),
            ['reason' => 'Hoàn combo do hủy suất'])->assertSessionHas('success');
        $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
        $this->post(route('admin.showtime-cancellation-issues.resolve', $issue), [
            'decision' => 'no_refund_due',
            'resolution_note' => 'Chưa thể đóng vì yêu cầu hoàn vẫn đang chờ chi.',
            'resolution_reference' => 'REVIEW-PENDING-1',
        ])->assertSessionHasErrors('issue');
        $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
        $this->assertSame('open', $issue->fresh()->status);
        $this->post(route('admin.food-refunds.settle', $refund),
            ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'FOOD-CANCEL-PAID'])->assertSessionHas('success');
        $this->assertSame('resolved', $issue->fresh()->status);
        $this->assertSame($admin->id, $issue->fresh()->resolved_by);
        $this->assertSame('FOOD-CANCEL-PAID', $issue->fresh()->resolution_reference);
    }

    public function test_food_issue_with_two_combos_closes_only_after_both_refunds_are_paid(): void
    {
        $ticket = $this->booking();
        $foods = collect();
        foreach ([20000, 30000] as $amount) {
            $food = FoodOrder::create(['order_id' => $ticket->order_id, 'ticket_id' => $ticket->id,
                'total_price' => $amount, 'status' => 'completed']);
            $product = FoodItem::create(['name' => 'Combo hủy suất '.$amount,
                'price' => $amount, 'status' => 'available']);
            $food->items()->create(['food_item_id' => $product->id, 'quantity' => 1,
                'fulfilled_quantity' => 0, 'price' => $amount, 'product_name' => $product->name]);
            Payment::create(['order_id' => $ticket->order_id, 'food_order_id' => $food->id,
                'amount' => $amount, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
            $foods->push($food);
        }
        $admin = User::factory()->create(['role' => 'admin']);
        app(ShowtimeCancellationService::class)->cancel($ticket->showtime_id, $admin->id, 'Rạp hủy suất');
        $issue = ShowtimeCancellationIssue::where('ticket_id', $ticket->id)
            ->where('kind', 'food_refund')->firstOrFail();
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('showtime_cancellation_issue_food_orders')
            ->where('issue_id', $issue->id)->count());

        $this->actingAs($admin);
        foreach ($foods as $index => $food) {
            $this->post(route('admin.food-orders.refund-request', $food),
                ['reason' => 'Hoàn combo do hủy suất'])->assertSessionHas('success');
            $refund = RefundRequest::where('food_order_id', $food->id)->firstOrFail();
            $this->post(route('admin.food-refunds.approve', $refund))->assertSessionHas('success');
            $this->post(route('admin.food-refunds.settle', $refund),
                ['refund_code' => $refund->referenceCode(), 'settlement_reference' => 'FOOD-CANCEL-'.$index])->assertSessionHas('success');
            $this->assertSame($index === 0 ? 'open' : 'resolved', $issue->fresh()->status);
        }
    }

    public function test_manager_can_close_food_review_only_with_documented_manual_decision(): void
    {
        $ticket = $this->booking();
        $issue = ShowtimeCancellationIssue::create(['showtime_id' => $ticket->showtime_id,
            'ticket_id' => $ticket->id, 'kind' => 'food_refund', 'status' => 'open',
            'detail' => 'Cần quyết định nghiệp vụ sau khi đối chiếu chứng từ.']);
        $remoteCinema = Cinema::create(['name' => 'Rạp ngoài quyền', 'address' => 'Test', 'city' => 'HCM']);
        $remote = User::factory()->create(['role' => 'manager', 'cinema_id' => $remoteCinema->id]);
        $local = User::factory()->create(['role' => 'manager',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $payload = ['decision' => 'no_refund_due',
            'resolution_note' => 'Đã kiểm tra phiếu giao, khách xác nhận nhận đủ hàng.',
            'resolution_reference' => 'PICKUP-RECON-123'];
        $url = '/admin/showtime-cancellation-issues/'.$issue->id.'/resolve';

        $this->actingAs($remote)->post($url, $payload)->assertForbidden();
        $staff = User::factory()->create(['role' => 'staff',
            'cinema_id' => $ticket->showtime->room->cinema_id]);
        $this->actingAs($staff)->post($url, $payload)->assertForbidden();
        $this->actingAs($local)->post($url,
            ['decision' => 'no_refund_due'])->assertSessionHasErrors(['resolution_note', 'resolution_reference']);
        $this->assertSame('open', $issue->fresh()->status);
        $this->get(route('admin.showtimes.index'))->assertOk()
            ->assertSee('Ghi quyết định thủ công')
            ->assertSee(route('admin.showtime-cancellation-issues.resolve', $issue));
        $this->post($url, $payload)
            ->assertSessionHas('success');
        $this->assertSame('resolved', $issue->fresh()->status);
        $this->assertSame($local->id, $issue->fresh()->resolved_by);
        $this->assertSame('PICKUP-RECON-123', $issue->fresh()->resolution_reference);
        $this->get(route('admin.showtimes.index'))->assertOk()
            ->assertDontSee('Cần quyết định nghiệp vụ sau khi đối chiếu chứng từ.')
            ->assertSee('Ngoại lệ đã đối soát')->assertSee('PICKUP-RECON-123');
        $this->actingAs($remote)->get(route('admin.showtimes.index'))
            ->assertOk()->assertDontSee('PICKUP-RECON-123');
    }

    public function test_cancellation_issue_queue_pages_all_open_items_and_respects_cinema_scope(): void
    {
        $ticket = $this->booking();
        $room = $ticket->showtime->room;
        $last = null;
        for ($number = 1; $number <= 21; $number++) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'B', 'seat_number' => $number]);
            $last = Ticket::create(['showtime_id' => $ticket->showtime_id,
                'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
            ShowtimeCancellationIssue::create(['showtime_id' => $ticket->showtime_id,
                'ticket_id' => $last->id, 'kind' => 'ticket_refund',
                'status' => 'open', 'detail' => 'Cần đối soát']);
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.showtimes.index', ['issues_page' => 2]))
            ->assertOk()->assertSee('Vé #'.$last->id)
            ->assertSee(route('admin.tickets.show', $last));

        $remote = Cinema::create(['name' => 'Rạp khác', 'address' => '2 Test', 'city' => 'HCM']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $remote->id]);
        $this->actingAs($manager)->get(route('admin.showtimes.index'))
            ->assertOk()->assertDontSee('Ngoại lệ hủy suất cần đối soát');
    }

    public function test_used_ticket_stays_used_and_requires_manual_review_when_showtime_is_cancelled(): void
    {
        $ticket = $this->booking();
        $ticket->update(['status' => 'used']);
        $service = app(ShowtimeCancellationService::class);
        $service->cancel($ticket->showtime_id, null, 'Sự cố sau khi mở cửa');
        $service->cancel($ticket->showtime_id, null, 'Hủy lặp');

        $this->assertSame('used', $ticket->fresh()->status);
        $this->assertDatabaseCount('refund_requests', 0);
        $this->assertDatabaseCount('showtime_cancellation_issues', 1);
        $this->assertDatabaseHas('showtime_cancellation_issues', [
            'ticket_id' => $ticket->id, 'kind' => 'ticket_refund', 'status' => 'open',
        ]);
    }
}
