<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodOrder, Invoice, Movie, Order, Payment, RefundRequest, Room, Seat, Showtime, Ticket, User};
use App\Services\RevenueReportService;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class AdminRevenueReportTest extends TestCase
{
    use RefreshDatabase;

    private function history(): array
    {
        $customer = User::factory()->create();
        $movies = collect(['now_showing', 'inactive'])->map(fn ($status) => Movie::create(['title'=>'Phim '.$status,'duration'=>90,'status'=>$status]));
        $cinemas = collect(['A','B'])->map(fn ($name) => Cinema::create(['name'=>'Rạp '.$name,'address'=>'Test','city'=>'HCM','status'=>'active']));
        $tickets = collect();
        foreach ([[0,0,'confirmed',100000.25,'paid'],[0,1,'used',200000.50,'paid'],[1,0,'cancelled',50000,'refunded'],[1,1,'pending',999999,'failed']] as $i=>[$m,$c,$status,$amount,$paymentStatus]) {
            $room = Room::create(['cinema_id'=>$cinemas[$c]->id,'name'=>'Rạp '.$i,'type'=>'2D','total_seats'=>1]);
            $seat = Seat::create(['room_id'=>$room->id,'seat_row'=>'A','seat_number'=>1,'seat_type'=>'normal','status'=>1,'extra_price'=>0]);
            $show = Showtime::create(['movie_id'=>$movies[$m]->id,'room_id'=>$room->id,'start_time'=>'2026-11-01 10:00:00','end_time'=>'2026-11-01 12:00:00','status'=>'active','base_price'=>70000]);
            $ticket = Ticket::create(['user_id'=>$customer->id,'showtime_id'=>$show->id,'seat_id'=>$seat->id,'price'=>70000,'status'=>$status,'booked_at'=>'2026-09-30 10:00:00']);
            Payment::create(['ticket_id'=>$ticket->id,'amount'=>$amount,'method'=>$c===0?'cash':'momo','status'=>$paymentStatus,'paid_at'=>'2026-10-05 12:00:00']);
            $tickets->push($ticket);
        }
        Payment::create(['ticket_id'=>$tickets[0]->id,'amount'=>999999,'method'=>'momo','status'=>'failed','paid_at'=>'2026-10-05 11:00:00']);
        Invoice::create(['user_id'=>$customer->id,'ticket_id'=>$tickets[0]->id,'total_amount'=>300000.75,'invoice_code'=>'REPORT-ONE']);
        FoodOrder::create(['user_id'=>$customer->id,'ticket_id'=>$tickets[0]->id,'total_price'=>30000,'status'=>'completed']);
        FoodOrder::create(['user_id'=>$customer->id,'ticket_id'=>$tickets[0]->id,'total_price'=>999999,'status'=>'pending']);
        return compact('movies','cinemas','tickets');
    }

    private function filters(array $extra = []): array
    {
        return array_merge(['from'=>'2026-10-01','to'=>'2026-10-31','movie_id'=>null,'cinema_id'=>null],$extra);
    }

    public function test_unallocated_shared_capture_stays_in_reconciliation_bucket_instead_of_anchor_movie(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp cần đối soát', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim chỉ là vé neo', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => '2026-10-18 18:00:00', 'end_time' => '2026-10-18 20:00:00', 'base_price' => 80000]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 120000]);
        $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $show->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed',
            'booked_at' => '2026-10-17 10:00:00']);
        FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 120000, 'method' => 'bank_transfer', 'status' => 'paid',
            'paid_at' => '2026-10-17 12:00:00']);

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(0, $report['summary']['received']);
        $this->assertEquals(0, $report['summary']['food_received']);
        $this->assertEquals(120000, $report['summary']['unallocated_received']);
        $this->assertEquals(1, $report['summary']['unallocated_captures']);
        $this->assertEquals(0, $report['movies']->firstWhere('id', $movie->id)['revenue']);
        $this->assertEquals(0, app(RevenueReportService::class)
            ->build($this->filters(['movie_id' => $movie->id]))['summary']['revenue']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.reports.index', $this->filters()))->assertOk()
            ->assertSee('Chờ đối soát khoản thu')->assertSee('120.000');
        $this->travelTo(\Carbon\Carbon::parse('2026-10-17 15:00:00'));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['revenue'] === 0.0
                && $stats['unallocated_revenue'] === 120000.0
                && $stats['paid_transactions'] === 1.0
                && $stats['transactions'] === 1.0
                && $stats['success_rate'] === 1.0)
            ->assertSee('Chờ đối soát khoản thu');
        $export = $this->get(route('admin.export', ['month' => 10, 'year' => 2026,
            'cinema_id' => $cinema->id]))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($export->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertIsString($sheet);
        $this->assertStringContainsString('Khoản thu chờ đối soát', $sheet);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'amount' => 120000]);
    }

    public function test_one_unallocated_capture_for_two_movies_is_not_assigned_to_the_anchor_even_when_amount_matches_it(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp hai phim', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 70000]);
        $tickets = [];
        foreach (['Phim A', 'Phim B'] as $i => $title) {
            $movie = Movie::create(['title' => $title, 'duration' => 90, 'status' => 'now_showing']);
            $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
                'start_time' => '2026-10-18 18:00:00', 'end_time' => '2026-10-18 20:00:00',
                'base_price' => 70000]);
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $i + 1]);
            $tickets[] = Ticket::create(['order_id' => $order->id, 'showtime_id' => $show->id,
                'seat_id' => $seat->id, 'price' => 70000, 'status' => 'confirmed',
                'booked_at' => '2026-10-17 10:00:00']);
        }
        Payment::create(['order_id' => $order->id, 'ticket_id' => $tickets[0]->id,
            'amount' => 70000, 'method' => 'cash', 'status' => 'paid',
            'paid_at' => '2026-10-17 12:00:00']);

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(70000, $report['summary']['unallocated_received']);
        $this->assertEquals(0, $report['summary']['received']);
        $this->assertEquals(0, $report['movies']->sum('revenue'));
    }

    public function test_separate_paid_captures_in_one_order_remain_attributed_to_their_own_movies(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp hai khoản thu', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 140000]);
        foreach (['Phim riêng A', 'Phim riêng B'] as $i => $title) {
            $movie = Movie::create(['title' => $title, 'duration' => 90, 'status' => 'now_showing']);
            $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
                'start_time' => '2026-10-18 18:00:00', 'end_time' => '2026-10-18 20:00:00',
                'base_price' => 70000]);
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'B', 'seat_number' => $i + 1]);
            $ticket = Ticket::create(['order_id' => $order->id, 'showtime_id' => $show->id,
                'seat_id' => $seat->id, 'price' => 70000, 'status' => 'confirmed',
                'booked_at' => '2026-10-17 10:00:00']);
            Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
                'amount' => 70000, 'method' => 'cash', 'status' => 'paid',
                'paid_at' => '2026-10-17 12:00:00']);
        }

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(140000, $report['summary']['received']);
        $this->assertEquals(0, $report['summary']['unallocated_received']);
        $this->assertEquals([70000, 70000], $report['movies']->pluck('revenue')->all());
    }

    public function test_paid_no_show_remains_a_sold_ticket_and_is_reported_separately_from_cancellation(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp vắng mặt', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim vắng mặt', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->subHours(3), 'end_time' => now()->subHour(), 'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['user_id' => User::factory()->create()->id, 'showtime_id' => $show->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()->subDay()]);
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000, 'method' => 'cash',
            'status' => 'paid', 'paid_at' => now()->subDay()]);
        app(\App\Services\TicketExpiryService::class)->expireOverdue($ticket->id);

        $report = app(RevenueReportService::class)->build([
            'from' => now()->subDays(2)->toDateString(), 'to' => now()->toDateString(),
            'movie_id' => null, 'cinema_id' => null,
        ]);
        $this->assertEquals(80000, $report['summary']['revenue']);
        $this->assertEquals(1, $report['summary']['sold_tickets']);
        $this->assertEquals(1, $report['summary']['no_show_tickets']);
        $this->assertEquals(0, $report['summary']['cancelled_tickets']);
    }

    public function test_refund_is_booked_on_settlement_date_not_approval_date_without_erasing_receipt(): void
    {
        ['tickets' => $tickets] = $this->history();
        $ticket = $tickets[0];
        $payment = Payment::where('ticket_id', $ticket->id)->where('status', 'paid')->firstOrFail();
        $refund = RefundRequest::create(['ticket_id' => $ticket->id, 'payment_id' => $payment->id,
            'cinema_id' => $ticket->showtime->room->cinema_id, 'amount' => $payment->amount,
            'status' => 'approved', 'reason' => 'Rạp đổi lịch chiếu', 'approved_at' => '2026-11-18 10:00:00']);
        $ticket->update(['status' => 'cancelled']);

        $october = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(350000.75, $october['summary']['received']);
        $this->assertEquals(50000, $october['summary']['refunded']);
        $this->assertEquals(300000.75, $october['summary']['revenue']);

        $november = app(RevenueReportService::class)->build($this->filters(['from' => '2026-11-01', 'to' => '2026-11-30']));
        $this->assertEquals(0, $november['summary']['received']);
        $this->assertEquals(0, $november['summary']['refunded']);
        $refund->update(['status' => 'succeeded', 'settled_at' => '2026-11-19 10:00:00']);
        $november = app(RevenueReportService::class)->build($this->filters(['from' => '2026-11-01', 'to' => '2026-11-30']));
        $this->assertEquals(0, $november['summary']['refunded']);
        $refund->update(['settled_by' => User::factory()->create()->id, 'settlement_reference' => 'BANK-REF-123']);
        $november = app(RevenueReportService::class)->build($this->filters(['from' => '2026-11-01', 'to' => '2026-11-30']));
        $this->assertEquals(100000.25, $november['summary']['refunded']);
        $this->assertEquals(-100000.25, $november['summary']['revenue']);
        $this->assertEquals($refund->amount, abs($november['summary']['revenue']));
        foreach (['movies', 'cinemas', 'daily', 'matrix', 'methods'] as $key) {
            $this->assertEqualsWithDelta($november['summary']['revenue'], $november[$key]->sum('revenue'), 0.001);
        }
    }

    public function test_manager_report_and_export_are_limited_to_assigned_cinema(): void
    {
        ['cinemas' => $cinemas] = $this->history();
        foreach ([[$cinemas[0], 25000], [$cinemas[1], 40000]] as [$cinema, $amount]) {
            $sale = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter', 'status' => 'paid', 'total_amount' => $amount]);
            $food = FoodOrder::create(['order_id' => $sale->id, 'total_price' => $amount, 'status' => 'completed']);
            Payment::create(['order_id' => $sale->id, 'food_order_id' => $food->id,
                'amount' => $amount, 'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-05 12:00:00']);
        }
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemas[0]->id]);
        $this->actingAs($manager)->get(route('admin.reports.index', $this->filters()))->assertOk()
            ->assertViewHas('report', fn ($report) => count($report['cinemas']) === 1
                && (int) $report['cinemas'][0]['id'] === $cinemas[0]->id
                && (float) $report['summary']['received'] === 150000.25
                && (float) $report['summary']['food_revenue'] === 25000.0)
            ->assertViewHas('cinemaOptions', fn ($rows) => $rows->count() === 1);
        $this->get(route('admin.reports.index', $this->filters(['cinema_id' => $cinemas[1]->id])))->assertForbidden();
        $this->get(route('admin.reports.export', $this->filters(['cinema_id' => $cinemas[1]->id])))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'manager', 'cinema_id' => null]))
            ->get(route('admin.reports.index', $this->filters()))->assertForbidden();
    }

    public function test_money_refunds_and_ticket_counts_reconcile_without_invoice_or_combo_duplication(): void
    {
        $this->history();
        $report = app(RevenueReportService::class)->build($this->filters());
        $summary = $report['summary'];
        $this->assertEquals(350000.75,$summary['received']);
        $this->assertEquals(50000,$summary['refunded']);
        $this->assertEquals(300000.75,$summary['revenue']);
        $this->assertEquals(2,$summary['sold_tickets']);
        $this->assertEquals(1,$summary['used_tickets']);
        $this->assertEquals(2,$summary['failed_transactions']);
        $this->assertEquals(0,$summary['booked_tickets']);
        $this->assertEquals(1,$summary['combo_orders']);
        $this->assertEquals(30000,$summary['combo_value']);
        foreach (['movies','cinemas','daily','matrix','methods'] as $key) $this->assertEqualsWithDelta($summary['revenue'],$report[$key]->sum('revenue'),0.001);
        $this->assertSame('inactive',$report['movies'][1]['status']);
    }

    public function test_combined_filters_and_payment_date_fallback_include_archived_movies(): void
    {
        ['movies'=>$movies,'cinemas'=>$cinemas,'tickets'=>$tickets] = $this->history();
        Payment::where('ticket_id',$tickets[2]->id)->update(['paid_at'=>null,'created_at'=>'2026-10-06 14:00:00']);
        $report = app(RevenueReportService::class)->build($this->filters(['movie_id'=>$movies[1]->id,'cinema_id'=>$cinemas[0]->id]));
        $this->assertEquals(50000,$report['summary']['received']);
        $this->assertEquals(50000,$report['summary']['refunded']);
        $this->assertEquals(0,$report['summary']['revenue']);
        $this->assertSame('2026-10-06',$report['daily'][0]->date);
        $this->assertCount(1,$report['movies']);
        $this->assertCount(1,$report['cinemas']);
        $this->assertCount(1,$report['matrix']);
        $this->actingAs(User::factory()->create(['role'=>'manager', 'cinema_id'=>$cinemas[0]->id]))->get(route('admin.reports.index',$this->filters(['movie_id'=>$movies[1]->id,'tab'=>'movies'])))
            ->assertOk()->assertSee('Phim inactive')->assertSee('Đã lưu trữ')->assertSee('Phim tại từng rạp');
    }

    public function test_movie_filter_counts_only_food_payments_linked_to_that_movie(): void
    {
        ['movies' => $movies, 'tickets' => $tickets] = $this->history();
        $linkedFood = FoodOrder::create(['ticket_id' => $tickets[0]->id, 'total_price' => 25000,
            'status' => 'completed']);
        Payment::create(['food_order_id' => $linkedFood->id, 'amount' => 25000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-05 12:00:00']);
        $standaloneFood = FoodOrder::create(['total_price' => 40000, 'status' => 'completed']);
        Payment::create(['food_order_id' => $standaloneFood->id, 'amount' => 40000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-05 12:00:00']);

        $all = app(RevenueReportService::class)->build($this->filters());
        $selected = app(RevenueReportService::class)->build($this->filters(['movie_id' => $movies[0]->id]));
        $other = app(RevenueReportService::class)->build($this->filters(['movie_id' => $movies[1]->id]));

        $this->assertEquals(65000, $all['summary']['food_revenue']);
        $this->assertSame('Chưa xác định rạp', $all['cinemas']->firstWhere('id', null)['name']);
        $this->assertEquals(25000, $selected['summary']['food_revenue']);
        $this->assertSame(1, $selected['summary']['food_orders']);
        $this->assertEquals(0, $other['summary']['food_revenue']);
        $this->assertSame(0, $other['summary']['food_orders']);
        $linkedCinema = $tickets[0]->showtime->room->cinema_id;
        $byCinema = app(RevenueReportService::class)->build($this->filters([
            'movie_id' => $movies[0]->id, 'cinema_id' => $linkedCinema]));
        $this->assertEquals(25000, $byCinema['summary']['food_revenue']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.reports.index', $this->filters(['tab' => 'cinemas'])))
            ->assertOk()->assertSee('Chưa xác định rạp');
    }

    public function test_food_receipts_and_settled_refunds_reconcile_by_day_method_and_cinema(): void
    {
        $first = Cinema::create(['name' => 'Rạp hoàn đồ A', 'address' => 'Test', 'city' => 'HCM']);
        $second = Cinema::create(['name' => 'Rạp bán đồ B', 'address' => 'Test', 'city' => 'HCM']);
        $actor = User::factory()->create(['role' => 'admin']);
        foreach ([[$first, 70000, 'bank_transfer'], [$second, 30000, 'cash']] as [$cinema, $amount, $method]) {
            $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
                'status' => 'paid', 'total_amount' => $amount]);
            $food = FoodOrder::create(['order_id' => $order->id, 'total_price' => $amount,
                'status' => 'completed']);
            $payment = Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
                'amount' => $amount, 'method' => $method, 'status' => 'paid',
                'paid_at' => '2026-10-05 12:00:00']);
            if ($cinema->id === $first->id) {
                RefundRequest::create(['order_id' => $order->id, 'food_order_id' => $food->id,
                    'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
                    'amount' => 20000, 'status' => 'succeeded', 'reason' => 'Hoàn phần đồ chưa giao',
                    'settled_at' => '2026-10-06 11:00:00', 'settled_by' => $actor->id,
                    'settlement_reference' => 'FOOD-REF-TEST']);
            }
        }

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(100000, $report['summary']['food_received']);
        $this->assertEquals(20000, $report['summary']['food_refunded']);
        $this->assertEquals(80000, $report['summary']['food_revenue']);
        foreach (['foodDaily', 'foodMethods', 'foodCinemas'] as $key) {
            $this->assertEqualsWithDelta(80000, $report[$key]->sum('revenue'), 0.001);
        }
        $this->assertEquals(100000, $report['foodDaily']->firstWhere('date', '2026-10-05')->revenue);
        $this->assertEquals(-20000, $report['foodDaily']->firstWhere('date', '2026-10-06')->revenue);
        $this->assertEquals(50000, $report['foodMethods']->firstWhere('method', 'bank_transfer')->revenue);
        $this->assertEquals(50000, $report['foodCinemas']->firstWhere('id', $first->id)->revenue);
        $selected = app(RevenueReportService::class)->build($this->filters(['cinema_id' => $first->id]));
        $this->assertEquals(50000, $selected['summary']['food_revenue']);
        $this->assertEquals(50000, $selected['foodDaily']->sum('revenue'));
        $this->actingAs($actor)->get(route('admin.reports.index', $this->filters()))
            ->assertOk()->assertSee('Doanh thu bắp nước theo ngày')
            ->assertSee('Bắp nước theo phương thức');
        $this->get(route('admin.reports.index', $this->filters(['tab' => 'cinemas'])))
            ->assertOk()->assertSee('Doanh thu bắp nước');
        $export = $this->get(route('admin.reports.export', $this->filters()))->assertOk();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($export->baseResponse->getFile()->getPathname()));
        $workbook = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        $this->assertStringContainsString('Theo ngày bắp nước', $workbook);
        $this->assertStringContainsString('Theo rạp bắp nước', $workbook);
    }

    public function test_legacy_refunded_food_receipt_shows_equal_received_and_refunded_amounts(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp food cũ', 'address' => 'Test', 'city' => 'HCM']);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 10000]);
        $food = FoodOrder::create(['order_id' => $order->id, 'total_price' => 10000,
            'status' => 'cancelled']);
        Payment::create(['order_id' => $order->id, 'food_order_id' => $food->id,
            'amount' => 10000, 'method' => 'cash', 'status' => 'refunded',
            'paid_at' => '2026-10-05 10:00:00']);

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(10000, $report['summary']['food_received']);
        $this->assertEquals(10000, $report['summary']['food_refunded']);
        $this->assertEquals(0, $report['summary']['food_revenue']);
        $this->assertEquals(10000, $report['foodDaily']->first()->received);
        $this->assertEquals(10000, $report['foodDaily']->first()->refunded);
        $this->assertEquals(0, $report['foodDaily']->first()->revenue);
    }

    public function test_allocated_mixed_capture_reconciles_ticket_food_movie_and_settled_refunds(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp phân bổ báo cáo', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim báo cáo gộp', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => '2026-10-10 10:00:00', 'end_time' => '2026-10-10 12:00:00',
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 120000]);
        $ticket = Ticket::create(['order_id' => $order->id,
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => '2026-10-05 09:00:00']);
        $food = FoodOrder::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'total_price' => 40000, 'status' => 'completed']);
        $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'amount' => 120000, 'method' => 'bank_transfer', 'status' => 'paid',
            'paid_at' => '2026-10-05 10:00:00']);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['kind' => 'ticket', 'target_id' => $ticket->id, 'amount' => '80000.00'],
            ['kind' => 'food', 'target_id' => $food->id, 'amount' => '40000.00'],
        ], $admin, 'ARCHIVE-REPORT-1', 'Sao kê gộp vé và combo phân chia');

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(80000, $report['summary']['received']);
        $this->assertEquals(40000, $report['summary']['food_received']);
        $this->assertEquals(120000, $report['summary']['total_revenue']);
        $this->assertEquals(40000, $report['foodMethods']->firstWhere('method', 'bank_transfer')->received);
        $this->assertEquals(40000, $report['foodCinemas']->firstWhere('id', $cinema->id)->received);
        $movieReport = app(RevenueReportService::class)->build($this->filters(['movie_id' => $movie->id]));
        $this->assertEquals(40000, $movieReport['summary']['food_received']);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-08 12:00:00'));
        $this->actingAs($admin)->get(route('admin.dashboard', ['range' => 'month']))->assertOk()
            ->assertViewHas('stats', fn ($stats) => (float) $stats['revenue'] === 120000.0
                && (int) $stats['paid_transactions'] === 1
                && (int) $stats['transactions'] === 1)
            ->assertViewHas('paymentBreakdown', fn ($rows) => $rows->firstWhere('method', 'bank_transfer')->count === 1);

        RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $ticket->id,
            'payment_id' => $payment->id, 'cinema_id' => $cinema->id, 'amount' => 80000,
            'status' => 'succeeded', 'reason' => 'Hoàn phần vé', 'settled_by' => $admin->id,
            'settled_at' => '2026-10-06 11:00:00', 'settlement_reference' => 'BANK-REF-TICKET']);
        RefundRequest::create(['order_id' => $order->id, 'ticket_id' => null,
            'food_order_id' => $food->id, 'payment_id' => $payment->id,
            'cinema_id' => $cinema->id, 'amount' => 40000,
            'status' => 'succeeded', 'reason' => 'Hoàn phần food', 'settled_by' => $admin->id,
            'settled_at' => '2026-10-07 11:00:00', 'settlement_reference' => 'BANK-REF-FOOD']);
        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(80000, $report['summary']['refunded']);
        $this->assertEquals(40000, $report['summary']['food_refunded']);
        $this->assertEquals(0, $report['summary']['total_revenue']);
        $this->assertEquals(120000, $report['summary']['received'] + $report['summary']['food_received']);
    }

    public function test_one_capture_allocated_to_two_seats_counts_as_one_paid_transaction_in_report_and_export(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp hai ghế', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng hai ghế', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim hai ghế', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => '2026-10-10 10:00:00', 'end_time' => '2026-10-10 12:00:00',
            'base_price' => 60000, 'status' => 'active']);
        $order = Order::create(['cinema_id' => $cinema->id, 'source' => 'online',
            'status' => 'paid', 'total_amount' => 120000]);
        $tickets = collect([1, 2])->map(function ($number) use ($order, $room, $showtime) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
            return Ticket::create(['order_id' => $order->id, 'showtime_id' => $showtime->id,
                'seat_id' => $seat->id, 'price' => 60000, 'status' => 'confirmed',
                'booked_at' => '2026-10-05 09:00:00']);
        });
        $payment = Payment::create(['order_id' => $order->id, 'ticket_id' => $tickets[0]->id,
            'amount' => 120000, 'method' => 'cash', 'status' => 'paid',
            'paid_at' => '2026-10-05 10:00:00']);
        $admin = User::factory()->create(['role' => 'admin']);
        app(PaymentAllocationService::class)->allocate($payment->id,
            $tickets->map(fn ($ticket) => ['kind' => 'ticket', 'target_id' => $ticket->id,
                'amount' => '60000.00'])->all(), $admin, 'ARCHIVE-SEATS-1', 'Chia khoản thu theo hai ghế');

        $report = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(120000, $report['summary']['received']);
        $this->assertEquals(2, $report['summary']['sold_tickets']);
        foreach (['summary', 'movies', 'cinemas', 'daily', 'methods', 'matrix'] as $key) {
            $row = $key === 'summary' ? $report[$key] : (array) $report[$key]->first();
            $this->assertEquals(1, $row['paid_transactions']);
            $this->assertEquals(1, $row['transactions']);
        }
        $this->assertCount(2, app(RevenueReportService::class)->details($this->filters())->get());

        $response = $this->actingAs($admin)->get(route('admin.reports.export', $this->filters()))
            ->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        try {
            $raw = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('<t>Giao dịch vé đã thanh toán</t>', $raw);
            $summary = simplexml_load_string($raw);
            $this->assertNotFalse($summary);
            $paidRow = null;
            foreach ($summary->sheetData->row as $row) {
                if ((string) $row->c[0]->is->t === 'Giao dịch vé đã thanh toán') {
                    $paidRow = $row;
                    break;
                }
            }
            $this->assertNotNull($paidRow);
            $this->assertSame('Giao dịch vé đã thanh toán', (string) $paidRow->c[0]->is->t);
            $this->assertSame('1', (string) $paidRow->c[1]->v);
        } finally {
            $zip->close();
            if (is_file($path)) unlink($path);
        }

        RefundRequest::create(['order_id' => $order->id, 'ticket_id' => $tickets[1]->id,
            'payment_id' => $payment->id, 'cinema_id' => $cinema->id,
            'amount' => 60000, 'status' => 'succeeded', 'reason' => 'Hoàn ghế A2',
            'settled_by' => $admin->id, 'settled_at' => '2026-10-06 11:00:00',
            'settlement_reference' => 'BANK-REF-SEAT-2']);
        $afterRefund = app(RevenueReportService::class)->build($this->filters());
        $this->assertEquals(120000, $afterRefund['summary']['received']);
        $this->assertEquals(60000, $afterRefund['summary']['refunded']);
        $this->assertEquals(60000, $afterRefund['summary']['revenue']);
        $this->assertEquals(1, $afterRefund['summary']['paid_transactions']);
        $this->assertEquals(1, $afterRefund['summary']['refunded_transactions']);
        $this->assertEquals(2, $afterRefund['summary']['transactions']);
    }

    public function test_empty_report_and_pagination_preserve_filters_and_totals(): void
    {
        foreach (range(1,18) as $i) Movie::create(['title'=>sprintf('Phim %02d',$i),'duration'=>90,'status'=>'inactive']);
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.reports.index',$this->filters(['tab'=>'movies','movies_page'=>2])))
            ->assertOk()->assertViewHas('movieRows',fn ($rows) => $rows->currentPage()===2 && $rows->total()===18 && $rows->count()===3 && str_contains($rows->url(1),'from=2026-10-01'))
            ->assertViewHas('report',fn ($report) => $report['summary']['revenue']===0.0 && $report['summary']['combo_orders']===0);
    }

    public function test_report_and_export_require_permission_and_validate_dates(): void
    {
        $cinema = Cinema::create(['name'=>'Rạp cho quản lý', 'address'=>'Test', 'city'=>'HCM']);
        $this->actingAs(User::factory()->create(['role'=>'staff', 'cinema_id'=>$cinema->id]));
        $this->get(route('admin.reports.index'))->assertForbidden();
        $this->get(route('admin.reports.export'))->assertForbidden();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.reports.index'));
        $this->actingAs(User::factory()->create(['role'=>'manager', 'cinema_id'=>$cinema->id]));
        $this->get(route('admin.reports.index',['from'=>'2026-10-10','to'=>'2026-10-01']))->assertSessionHasErrors('to');
        $this->get(route('admin.reports.index',['movie_id'=>99999]))->assertSessionHasErrors('movie_id');
        $this->get(route('admin.reports.index',['from'=>'invalid']))->assertSessionHasErrors('from');
    }

    public function test_export_has_ticket_and_food_sheets_numeric_amounts_and_all_transactions(): void
    {
        ['tickets'=>$tickets] = $this->history();
        for ($i=0;$i<21;$i++) Payment::create(['ticket_id'=>$tickets[0]->id,'amount'=>1.25,'method'=>'cash','status'=>'failed','paid_at'=>'2026-10-05 12:00:00']);
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $response = $this->get(route('admin.reports.export',$this->filters()))->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive(); $this->assertTrue($zip->open($path));
        try {
            $workbook = $zip->getFromName('xl/workbook.xml');
            $xml = simplexml_load_string($workbook);
            $this->assertCount(12,$xml->sheets->sheet);
            $this->assertStringContainsString('Chi tiết giao dịch',$workbook);
            $this->assertStringContainsString('Theo ngày bắp nước',$workbook);
            $this->assertStringContainsString('Giao dịch bắp nước',$workbook);
            $this->assertStringContainsString('Khoản chờ đối soát',$workbook);
            $details = simplexml_load_string($zip->getFromName('xl/worksheets/sheet10.xml'));
            $this->assertCount(27,$details->sheetData->row);
            $this->assertStringContainsString('<v>100000.25</v>',$zip->getFromName('xl/worksheets/sheet10.xml'));
            $this->assertStringContainsString('<cols>', $zip->getFromName('xl/worksheets/sheet10.xml'));
            $this->assertStringContainsString('state="frozen"', $zip->getFromName('xl/worksheets/sheet10.xml'));
            $this->assertStringContainsString('<autoFilter ref="A1:O27"/>', $zip->getFromName('xl/worksheets/sheet10.xml'));
            $summary = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertNotFalse(simplexml_load_string($summary));
            $this->assertStringContainsString('<v>300000.75</v>',$summary);
        } finally { $zip->close(); if (is_file($path)) unlink($path); }
    }

    public function test_export_uses_bank_label_and_includes_food_transaction_detail(): void
    {
        ['tickets' => $tickets] = $this->history();
        $ticketPayment = Payment::where('ticket_id', $tickets[0]->id)->where('status', 'paid')->firstOrFail();
        $ticketPayment->update(['method' => 'bank_transfer']);
        $food = FoodOrder::where('ticket_id', $tickets[0]->id)->where('status', 'completed')->firstOrFail();
        $foodPayment = Payment::create(['food_order_id' => $food->id, 'amount' => 30000,
            'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => '2026-10-05 13:00:00']);

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.reports.export', $this->filters()))->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        try {
            $this->assertStringContainsString('Ngân hàng', $zip->getFromName('xl/worksheets/sheet6.xml'));
            $this->assertStringContainsString('Ngân hàng', $zip->getFromName('xl/worksheets/sheet10.xml'));
            $foodDetails = $zip->getFromName('xl/worksheets/sheet11.xml');
            $this->assertStringContainsString('Ngân hàng', $foodDetails);
            $this->assertStringContainsString('<v>'.$foodPayment->id.'</v>', $foodDetails);
            $this->assertStringContainsString('<v>30000</v>', $foodDetails);
        } finally {
            $zip->close();
            if (is_file($path)) unlink($path);
        }
    }

    public function test_all_time_link_includes_older_payments(): void
    {
        ['tickets'=>$tickets] = $this->history();
        Payment::where('ticket_id',$tickets[0]->id)->where('status','paid')->update(['paid_at'=>'2024-01-01 10:00:00']);
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.reports.index',['period'=>'all']))->assertOk()
            ->assertViewHas('filters',fn ($filters) => $filters['from']==='2024-01-01');
    }
}
