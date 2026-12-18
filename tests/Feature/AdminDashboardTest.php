<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private ?User $customer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-12 12:00:00'));
    }

    private function cinema(string $name): Cinema
    {
        return Cinema::create(['name'=>$name,'address'=>'Test','city'=>'HCM','status'=>'active']);
    }

    public function test_dashboard_can_read_legacy_payments_before_order_and_refund_migrations(): void
    {
        $this->payment($this->cinema('Rạp cũ'), '2026-10-12 10:00:00', 70000);
        Schema::drop('refund_requests');
        Schema::table('payments', fn ($table) => $table->dropForeign(['order_id']));
        Schema::table('payments', fn ($table) => $table->dropColumn('order_id'));

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 70000.0);
        $this->get(route('admin.export', ['month' => 10, 'year' => 2026]))->assertOk();
    }

    private function payment(Cinema $cinema, string $date, float $amount, string $status = 'paid', ?Movie $movie = null): Payment
    {
        $this->customer ??= User::factory()->create();
        $movie ??= Movie::first() ?? Movie::create(['title'=>'Phim thử nghiệm','duration'=>100,'status'=>'now_showing']);
        $room = Room::firstOrCreate(['cinema_id'=>$cinema->id,'name'=>'Rạp 1'],['type'=>'2D','total_seats'=>10,'status'=>'active']);
        $seat = Seat::create(['room_id'=>$room->id,'seat_row'=>'A','seat_number'=>$room->seats()->count()+1,'seat_type'=>'normal','status'=>1]);
        $show = Showtime::create(['movie_id'=>$movie->id,'room_id'=>$room->id,'start_time'=>now()->addHour(),'end_time'=>now()->addHours(3),'base_price'=>70000,'status'=>'active']);
        $ticket = Ticket::create(['user_id'=>$this->customer->id,'showtime_id'=>$show->id,'seat_id'=>$seat->id,'price'=>70000,
            'status'=>$status === 'paid' ? 'confirmed' : ($status === 'refunded' ? 'cancelled' : 'pending'),'booked_at'=>'2026-09-30 10:00:00']);
        DB::table('tickets')->where('id',$ticket->id)->update(['created_at'=>'2026-09-30 10:00:00']);
        return Payment::create(['ticket_id'=>$ticket->id,'amount'=>$amount,'method'=>'cash','status'=>$status,'paid_at'=>$date]);
    }

    public function test_paid_no_show_still_counts_as_a_sale_on_dashboard(): void
    {
        $payment = $this->payment($this->cinema('Rạp vắng mặt'), '2026-10-12 10:00:00', 70000);
        $ticket = $payment->ticket;
        $ticket->showtime->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHour()]);
        app(\App\Services\TicketExpiryService::class)->expireOverdue($ticket->id);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 70000.0 && $stats['bookings'] === 1.0)
            ->assertViewHas('topMovies', fn ($movies) => $movies->first()->bookings === 1);
    }

    public function test_manager_dashboard_cannot_read_another_cinemas_financial_or_operational_data(): void
    {
        $local = $this->cinema('Rạp được phân công');
        $remote = $this->cinema('Rạp khác');
        $this->payment($local, '2026-10-12 10:00:00', 70000);
        $this->payment($remote, '2026-10-12 10:00:00', 500000);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $local->id]);

        $this->actingAs($manager)->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 70000.0)
            ->assertViewHas('operations', fn ($counts) => $counts['shows_today'] === 1 && $counts['rooms'] === 1)
            ->assertViewHas('cinemas', fn ($rows) => $rows->pluck('id')->all() === [$local->id]);
        $this->get(route('admin.dashboard', ['cinema_id' => $remote->id]))->assertForbidden();
        $this->get(route('admin.export', ['cinema_id' => $remote->id]))->assertForbidden();
    }

    public function test_manager_dashboard_export_without_filter_only_contains_assigned_cinema(): void
    {
        $local = $this->cinema('Rạp được phân công');
        $remote = $this->cinema('Rạp khác');
        $this->payment($local, '2026-10-12 10:00:00', 70000);
        $this->payment($remote, '2026-10-12 10:00:00', 500000);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $local->id]);

        $response = $this->actingAs($manager)->get(route('admin.export', ['month' => 10, 'year' => 2026]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $this->assertIsString($sheet);
        $this->assertStringContainsString('<v>70000</v>', $sheet);
        $this->assertStringNotContainsString('<v>570000</v>', $sheet);
    }

    public function test_simultaneous_cinema_exports_keep_separate_download_files(): void
    {
        $a = $this->cinema('Rạp A');
        $b = $this->cinema('Rạp B');
        $this->payment($a, '2026-10-12 10:00:00', 70000);
        $this->payment($b, '2026-10-12 10:00:00', 500000);
        $first = $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $a->id]))
            ->get(route('admin.export', ['month' => 10, 'year' => 2026]))->assertOk();
        $second = $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $b->id]))
            ->get(route('admin.export', ['month' => 10, 'year' => 2026]))->assertOk();

        $firstPath = $first->baseResponse->getFile()->getPathname();
        $secondPath = $second->baseResponse->getFile()->getPathname();
        $this->assertNotSame($firstPath, $secondPath);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($firstPath));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<v>70000</v>', $sheet);
        $this->assertStringNotContainsString('<v>500000</v>', $sheet);
    }

    public function test_cinema_dashboard_export_includes_legacy_standalone_food_receipts(): void
    {
        $cinema = $this->cinema('Rạp đồ ăn cũ');
        $seller = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $food = \App\Models\FoodOrder::create(['sold_by' => $seller->id, 'total_price' => 25000, 'status' => 'completed']);
        Payment::create(['food_order_id' => $food->id, 'amount' => 25000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-12 10:00:00']);

        $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]))
            ->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 25000.0)
            ->assertViewHas('chart', fn ($chart) => array_sum(array_column($chart, 'revenue')) === 25000.0)
            ->assertViewHas('topCinemas', fn ($rows) => $rows->count() === 1 && (float) $rows[0]->revenue === 25000.0)
            ->assertViewHas('paymentBreakdown', fn ($rows) => $rows->count() === 1 && (float) $rows[0]->total === 25000.0);
        $response = $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]))
            ->get(route('admin.export', ['month' => 10, 'year' => 2026]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<v>25000</v>', $sheet);
    }

    public function test_food_payment_linked_to_a_ticket_without_seller_is_attributed_to_tickets_cinema(): void
    {
        $cinema = $this->cinema('Rạp combo theo vé cũ');
        $ticketPayment = $this->payment($cinema, '2026-10-12 10:00:00', 70000);
        $food = \App\Models\FoodOrder::create(['ticket_id' => $ticketPayment->ticket_id,
            'total_price' => 25000, 'status' => 'completed']);
        Payment::create(['food_order_id' => $food->id, 'amount' => 25000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-12 10:10:00']);

        $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => $cinema->id]))
            ->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 95000.0)
            ->assertViewHas('topCinemas', fn ($rows) => $rows->count() === 1
                && (float) $rows[0]->revenue === 95000.0);
    }

    public function test_settled_food_refund_reduces_every_dashboard_financial_total_for_its_cinema(): void
    {
        $cinema = $this->cinema('Rạp hoàn bắp nước');
        $order = \App\Models\Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 70000]);
        $seller = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $food = \App\Models\FoodOrder::create(['order_id' => $order->id, 'sold_by' => $seller->id,
            'total_price' => 70000, 'status' => 'cancelled']);
        $payment = Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 70000, 'method' => 'bank_transfer', 'status' => 'paid',
            'paid_at' => '2026-10-12 10:00:00']);
        $admin = User::factory()->create(['role' => 'admin']);
        RefundRequest::create(['food_order_id' => $food->id, 'order_id' => $order->id,
            'payment_id' => $payment->id, 'cinema_id' => $cinema->id, 'amount' => '70000.00',
            'status' => 'succeeded', 'reason' => 'Hoàn đồ chưa giao',
            'settled_at' => '2026-10-12 11:00:00', 'settled_by' => $admin->id,
            'settlement_reference' => 'BANK-FOOD-REF-1']);

        $this->actingAs($admin)->get(route('admin.dashboard', ['cinema_id' => $cinema->id]))
            ->assertOk()->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 0.0)
            ->assertViewHas('chart', fn ($chart) => array_sum(array_column($chart, 'revenue')) === 0.0)
            ->assertViewHas('topCinemas', fn ($rows) => $rows->count() === 1 && (float) $rows[0]->revenue === 0.0)
            ->assertViewHas('paymentBreakdown', fn ($rows) => $rows->count() === 1 && (float) $rows[0]->total === 0.0);
        $response = $this->get(route('admin.export', ['cinema_id' => $cinema->id,
            'month' => 10, 'year' => 2026]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<v>0</v>', $sheet);
        $this->assertStringContainsString('Tổng doanh thu vé và bắp nước (VND)', $sheet);
        $this->assertStringContainsString('<v>70000</v>', $sheet);
    }

    public function test_settled_refund_reduces_dashboard_card_chart_and_export_on_payout_date(): void
    {
        $cinema = $this->cinema('Rạp hoàn tiền dashboard');
        $payment = $this->payment($cinema, '2026-10-12 10:00:00', 100000);
        $admin = User::factory()->create(['role' => 'admin']);
        RefundRequest::create(['ticket_id' => $payment->ticket_id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'amount' => '40000.00', 'status' => 'succeeded',
            'reason' => 'Đã hoàn tiền', 'settled_at' => '2026-10-12 11:00:00',
            'settled_by' => $admin->id, 'settlement_reference' => 'BANK-REF-789']);

        $this->actingAs($admin)->get(route('admin.dashboard', ['cinema_id' => $cinema->id]))
            ->assertOk()->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 60000.0)
            ->assertViewHas('chart', fn ($chart) => array_sum(array_column($chart, 'revenue')) === 60000.0);
        $report = app(\App\Services\RevenueReportService::class)->build([
            'from' => '2026-10-01', 'to' => '2026-10-12', 'cinema_id' => $cinema->id, 'movie_id' => null]);
        $this->assertEquals(60000, $report['summary']['revenue']);

        $response = $this->get(route('admin.export', ['cinema_id' => $cinema->id,
            'month' => 10, 'year' => 2026]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertIsString($sheet);
        $this->assertStringContainsString('<v>60000</v>', $sheet);
    }

    public function test_ticket_food_and_refund_reconcile_between_dashboard_report_and_xlsx(): void
    {
        $cinema = $this->cinema('Rạp đối chiếu hỗn hợp');
        $payment = $this->payment($cinema, '2026-10-12 10:00:00', 100000);
        $seller = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $food = \App\Models\FoodOrder::create(['sold_by' => $seller->id,
            'total_price' => 25000, 'status' => 'completed']);
        Payment::create(['food_order_id' => $food->id, 'amount' => 25000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-12 10:30:00']);
        $admin = User::factory()->create(['role' => 'admin']);
        RefundRequest::create(['ticket_id' => $payment->ticket_id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'amount' => '40000.00', 'status' => 'succeeded',
            'reason' => 'Đã hoàn tiền', 'settled_at' => '2026-10-12 11:00:00',
            'settled_by' => $admin->id, 'settlement_reference' => 'BANK-REF-791']);

        $this->actingAs($admin)->get(route('admin.dashboard', ['cinema_id' => $cinema->id]))
            ->assertOk()->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 85000.0)
            ->assertViewHas('chart', fn ($chart) => array_sum(array_column($chart, 'revenue')) === 85000.0)
            ->assertViewHas('paymentBreakdown', fn ($rows) => (float) $rows->sum('total') === 85000.0);
        $report = app(\App\Services\RevenueReportService::class)->build([
            'from' => '2026-10-01', 'to' => '2026-10-12', 'cinema_id' => $cinema->id, 'movie_id' => null]);
        $this->assertEquals(85000, $report['summary']['total_revenue']);

        $response = $this->get(route('admin.export', ['month' => 10, 'year' => 2026,
            'cinema_id' => $cinema->id]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<v>85000</v>', $sheet);
    }

    public function test_refund_only_day_remains_visible_as_negative_revenue_on_chart(): void
    {
        $cinema = $this->cinema('Rạp hoàn tiền hôm nay');
        $payment = $this->payment($cinema, '2026-10-11 10:00:00', 100000);
        $admin = User::factory()->create(['role' => 'admin']);
        RefundRequest::create(['ticket_id' => $payment->ticket_id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'amount' => '40000.00', 'status' => 'succeeded',
            'reason' => 'Đã hoàn tiền', 'settled_at' => '2026-10-12 11:00:00',
            'settled_by' => $admin->id, 'settlement_reference' => 'BANK-REF-790']);

        $this->actingAs($admin)->get(route('admin.dashboard', ['range' => 'day', 'cinema_id' => $cinema->id]))
            ->assertOk()->assertViewHas('stats', fn ($stats) => $stats['revenue'] === -40000.0)
            ->assertViewHas('chart', fn ($chart) => $chart[11]['revenue'] === -40000.0)
            ->assertSee('class="db-chart-bar is-negative"', false)
            ->assertSee('--db-bar-height:100%', false);
    }

    public function test_dashboard_export_uses_creation_date_when_paid_at_is_missing(): void
    {
        $cinema = $this->cinema('Rạp ngày thanh toán cũ');
        $payment = $this->payment($cinema, '2026-10-12 10:00:00', 70000);
        DB::table('payments')->where('id', $payment->id)->update([
            'paid_at' => null, 'created_at' => '2026-10-12 10:00:00']);

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.export', ['month' => 10, 'year' => 2026, 'cinema_id' => $cinema->id]))
            ->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<v>70000</v>', $sheet);
    }

    public function test_cinema_period_cards_charts_and_rankings_reconcile_by_payment_date(): void
    {
        $a=$this->cinema('Rạp A'); $b=$this->cinema('Rạp B');
        $this->payment($a,'2026-10-12 10:00:00',100000);
        $this->payment($a,'2026-10-05 10:00:00',70000);
        $this->payment($a,'2026-09-11 10:00:00',50000);
        $this->payment($a,'2026-09-20 10:00:00',900000);
        $this->payment($a,'2026-10-20 10:00:00',999999);
        $this->payment($b,'2026-10-12 10:00:00',500000);
        $this->payment($a,'2026-10-05 10:00:00',90000,'refunded');
        $this->payment($a,'2026-10-05 10:00:00',99000,'failed');
        $fallback=$this->payment($a,'2026-10-06 10:00:00',10000);
        DB::table('payments')->where('id',$fallback->id)->update(['paid_at'=>null,'created_at'=>'2026-10-06 10:00:00']);
        $archived=Movie::create(['title'=>'Phim đã lưu trữ','duration'=>100,'status'=>'inactive']);
        $this->payment($a,'2026-10-07 10:00:00',30000,'paid',$archived);
        $count=Payment::count();
        $response=$this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.dashboard',['cinema_id'=>$a->id]))->assertOk();
        $response->assertViewHas('stats',fn ($s)=>$s['revenue']===210000.0 && $s['revenue_previous']===50000.0 && $s['revenue_change']===320.0
            && $s['bookings']===4.0 && $s['active_users']===1.0 && $s['transactions']===6.0);
        $response->assertViewHas('chart',fn ($chart)=>count($chart)===12 && array_sum(array_column($chart,'revenue'))===210000.0 && array_sum(array_column($chart,'bookings'))===4);
        $response->assertViewHas('topMovies',fn ($rows)=>$rows->sum('revenue')==210000 && $rows->contains('status','inactive'));
        $response->assertViewHas('topCinemas',fn ($rows)=>$rows->count()===1 && $rows[0]->id===$a->id);
        $response->assertViewHas('paymentBreakdown',fn ($rows)=>$rows->sum('total')==210000 && $rows->sum('count')===4);
        $response->assertSee('Đã lưu trữ')->assertSee(route('admin.reports.export',['from'=>'2026-10-01','to'=>'2026-10-12','cinema_id'=>$a->id]));
        $this->assertSame($count,Payment::count());
    }

    public function test_ticket_count_is_not_multiplied_by_payment_attempts_or_duplicate_successes(): void
    {
        $a=$this->cinema('Rạp A'); $first=$this->payment($a,'2026-10-05 10:00:00',70000);
        foreach (['paid'=>30000,'failed'=>90000] as $status=>$amount) Payment::create(['ticket_id'=>$first->ticket_id,'amount'=>$amount,'method'=>'momo','status'=>$status,'paid_at'=>'2026-10-06 11:00:00']);
        $this->actingAs(User::factory()->create(['role'=>'manager','cinema_id'=>$a->id]))->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats',fn ($s)=>$s['revenue']===100000.0 && $s['bookings']===1.0 && $s['transactions']===3.0 && $s['paid_transactions']===2.0)
            ->assertViewHas('chart',fn ($rows)=>array_sum(array_column($rows,'bookings'))===1 && $rows[4]['bookings']===1 && $rows[5]['bookings']===0)
            ->assertViewHas('topMovies',fn ($rows)=>$rows[0]->bookings===1);
    }

    public function test_day_and_year_periods_have_correct_buckets_and_keep_same_elapsed_comparisons(): void
    {
        $a=$this->cinema('Rạp A');
        $this->payment($a,'2026-10-12 10:00:00',100000);
        $this->payment($a,'2026-10-11 09:00:00',50000);
        $this->payment($a,'2026-01-15 10:00:00',20000);
        $this->payment($a,'2025-10-12 09:00:00',10000);
        $this->payment($a,'2025-11-12 09:00:00',900000);
        $this->actingAs(User::factory()->create(['role'=>'manager','cinema_id'=>$a->id]))->get(route('admin.dashboard',['range'=>'day']))->assertOk()
            ->assertViewHas('stats',fn ($s)=>$s['revenue']===100000.0 && $s['revenue_previous']===50000.0)
            ->assertViewHas('chart',fn ($rows)=>count($rows)===24 && $rows[10]['revenue']===100000.0 && $rows[10]['label']==='10h');
        $this->get(route('admin.dashboard',['range'=>'year']))->assertOk()
            ->assertViewHas('stats',fn ($s)=>$s['revenue']===170000.0 && $s['revenue_previous']===10000.0)
            ->assertViewHas('chart',fn ($rows)=>count($rows)===10 && $rows[0]['revenue']===20000.0 && $rows[9]['revenue']===150000.0);
    }

    public function test_empty_previous_period_does_not_invent_a_percentage_and_empty_charts_remain_empty(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats',fn ($s)=>$s['revenue_change']===null && $s['success_rate_change']===null)
            ->assertViewHas('chart',fn ($rows)=>array_sum(array_column($rows,'revenue'))===0.0)->assertSee('Chưa có dữ liệu xếp hạng');
        $this->payment($this->cinema('Rạp A'),'2026-10-12 10:00:00',100000);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Kỳ trước chưa có dữ liệu')
            ->assertViewHas('stats',fn ($s)=>$s['revenue_change']===null && $s['success_rate_change']===null);
    }

    public function test_leap_day_comparison_is_clamped_to_a_real_day(): void
    {
        $this->travelTo(Carbon::parse('2024-02-29 12:00:00'));
        $a=$this->cinema('Rạp A');
        $this->payment($a,'2024-02-29 10:00:00',70000);
        $this->payment($a,'2023-02-28 10:00:00',50000);
        $this->payment($a,'2023-03-01 10:00:00',900000);
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.dashboard',['range'=>'year']))->assertOk()
            ->assertViewHas('stats',fn ($s)=>$s['revenue_previous']===50000.0)
            ->assertViewHas('comparisonLabel','01/01/2023 – 28/02/2023');
    }

    public function test_operational_counts_follow_selected_cinema_and_skip_cancelled_shows(): void
    {
        $a=$this->cinema('Rạp A'); $b=$this->cinema('Rạp B');
        $paid=$this->payment($a,'2026-10-12 10:00:00',70000);
        $this->payment($b,'2026-10-12 10:00:00',70000);
        $cancelled=$this->payment($a,'2026-10-12 10:00:00',70000);
        $cancelled->ticket->showtime->update(['status'=>'cancelled']);
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.dashboard',['cinema_id'=>$a->id]))->assertOk()
            ->assertViewHas('operations',fn ($s)=>$s['shows_today']===1 && $s['ready']===1 && $s['cinemas']===1 && $s['rooms']===1)
            ->assertViewHas('nextShows',fn ($rows)=>$rows->count()===1 && $rows[0]->id===$paid->ticket->showtime_id);
    }

    public function test_custom_permissions_hide_financial_data_and_unavailable_shortcuts(): void
    {
        $cinema = $this->cinema('Rạp phân quyền');
        $this->actingAs(User::factory()->create(['role'=>'staff','cinema_id'=>$cinema->id,'admin_permissions'=>['dashboard.view','movies.manage']]))
            ->get(route('admin.dashboard'))->assertOk()->assertViewHas('stats',null)->assertDontSee('Tổng doanh thu')->assertDontSee('Tạo vé tại quầy')
            ->assertViewHas('quickLinks',fn ($links)=>$links->pluck('route')->all()===['admin.movies.index']);
        $this->actingAs(User::factory()->create(['role'=>'staff','cinema_id'=>$cinema->id,'admin_permissions'=>['dashboard.view','reports.view']]))
            ->get(route('admin.dashboard'))->assertOk()->assertSee('Tổng doanh thu')->assertViewHas('operations',[])->assertViewHas('quickLinks',fn ($links)=>$links->isEmpty());
        $this->actingAs(User::factory()->create(['role'=>'manager','cinema_id'=>$cinema->id,'admin_permissions'=>['dashboard.view']]))
            ->get(route('admin.dashboard'))->assertOk()->assertSee('Chưa có tác vụ quản lý')->assertDontSee(route('admin.tickets.index'));
    }

    public function test_invalid_filters_are_rejected_and_sidebar_content_order_matches_requested_order(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $this->get(route('admin.dashboard',['range'=>'invalid']))->assertSessionHasErrors('range');
        $this->get(route('admin.dashboard',['cinema_id'=>99999]))->assertSessionHasErrors('cinema_id');
        $response=$this->get(route('admin.dashboard'))->assertOk()->assertSee('Giao diện và nội dung');
        $dom=new \DOMDocument(); @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath=new \DOMXPath($dom);
        $nodes=$xpath->query('//div[contains(@class,"sidebar-group")][p[text()="Giao diện và nội dung"]]/a');
        $routes=[]; foreach($nodes as $node) $routes[]=$node->getAttribute('href');
        $this->assertSame(array_map(fn ($route)=>route($route),['admin.header-footer.index','admin.banners.index','admin.movies.index','admin.cinema-corner.index','admin.showtimes.index','admin.showtimes.schedule']),array_slice($routes,0,6));
    }
}
