<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodOrder, Invoice, Movie, Order, Payment, Room, Seat, Showtime, Ticket, User};
use App\Services\DataReconciliationService;
use App\Support\MoneyAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_separates_paid_mismatches_unpaid_invoices_and_one_cent_differences_without_writes(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $cinema = Cinema::create(['name' => 'Rạp đối soát v2', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đối soát v2', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 100000, 'status' => 'active',
        ]);

        $orders = [];
        $tickets = [];
        foreach ([1, 2, 3] as $number) {
            $orders[$number] = Order::create([
                'user_id' => $customer->id, 'source' => 'online', 'status' => 'paid',
                'total_amount' => $number === 3 ? '575000.00' : '100000.00',
            ]);
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
            $tickets[$number] = Ticket::create([
                'order_id' => $orders[$number]->id, 'user_id' => $customer->id,
                'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
                'price' => 100000, 'status' => 'confirmed', 'booked_at' => now(),
            ]);
            Invoice::create([
                'order_id' => $orders[$number]->id, 'user_id' => $customer->id,
                'ticket_id' => $tickets[$number]->id, 'invoice_code' => "V2-{$number}",
                'total_amount' => $number === 3 ? '575000.00' : ($number === 1 ? '50000.00' : '100000.00'),
            ]);
        }

        Invoice::create(['order_id' => $orders[1]->id, 'user_id' => $customer->id,
            'ticket_id' => $tickets[1]->id, 'invoice_code' => 'V2-1-EXTRA', 'total_amount' => '50000.00']);
        Payment::create(['order_id' => $orders[1]->id, 'ticket_id' => $tickets[1]->id,
            'amount' => '45000.00', 'method' => 'cash', 'status' => 'paid']);
        Payment::create(['order_id' => $orders[1]->id, 'ticket_id' => $tickets[1]->id,
            'amount' => '45000.00', 'method' => 'cash', 'status' => 'paid']);
        Payment::create(['order_id' => $orders[2]->id, 'ticket_id' => $tickets[2]->id,
            'amount' => '100000.00', 'method' => 'cash', 'status' => 'failed']);
        Payment::create(['order_id' => $orders[3]->id, 'ticket_id' => $tickets[3]->id,
            'amount' => '575000.01', 'method' => 'cash', 'status' => 'paid']);
        $unlinkedPayment = Payment::create(['ticket_id' => $tickets[1]->id,
            'amount' => '10.00', 'method' => 'cash', 'status' => 'paid']);
        $unlinkedInvoice = Invoice::create(['user_id' => $customer->id,
            'ticket_id' => $tickets[1]->id, 'invoice_code' => 'V2-UNLINKED',
            'total_amount' => '20.00']);

        $before = [Order::count(), Ticket::count(), Payment::count(), Invoice::count()];
        $report = app(DataReconciliationService::class)->report();

        $this->assertSame(66501001, $report['amounts']['paid_total_cents']);
        $this->assertSame(77502000, $report['amounts']['invoice_total_cents']);
        $this->assertSame([$orders[1]->id], array_column($report['issues']['invoice_paid_mismatches'], 'order_id'));
        $this->assertSame(1000000, $report['issues']['invoice_paid_mismatches'][0]['difference_cents']);
        $this->assertSame([$orders[2]->id], $report['issues']['invoice_without_paid_payment']);
        $this->assertSame([$orders[3]->id], $report['issues']['invoice_paid_within_one_cent']);
        $this->assertSame(['count' => 1, 'ids' => [$unlinkedPayment->id]], $report['issues']['payments_without_order']);
        $this->assertSame(['count' => 1, 'ids' => [$unlinkedInvoice->id]], $report['issues']['invoices_without_order']);
        $this->assertSame([Order::count(), Ticket::count(), Payment::count(), Invoice::count()], $before);
    }

    public function test_money_amount_uses_decimal_strings_without_float_rounding(): void
    {
        $this->assertSame(57500001, MoneyAmount::toCents('575000.01'));
        $this->assertSame(-125, MoneyAmount::toCents('-1.25'));
        $this->assertSame('575000.01', MoneyAmount::fromCents(57500001));
        $this->assertSame('-92233720368547758.08', MoneyAmount::fromCents(PHP_INT_MIN));
    }

    public function test_report_finds_missing_showtime_and_food_payment_references_without_repairing_them(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $user = User::factory()->create(['role' => 'customer']);
        $cinema = Cinema::create(['name' => 'Rạp dữ liệu cũ', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['user_id' => $user->id, 'showtime_id' => 999999,
            'seat_id' => $seat->id, 'price' => 70000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'food_order_id' => 999999,
            'amount' => 70000, 'method' => 'cash', 'status' => 'paid']);

        $report = app(DataReconciliationService::class)->report();
        $this->assertSame(['count' => 1, 'ids' => [$ticket->id]], $report['issues']['tickets_missing_showtime']);
        $this->assertSame(['count' => 1, 'ids' => [$payment->id]], $report['issues']['payments_missing_food_order']);
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'showtime_id' => 999999]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'food_order_id' => 999999]);
    }

    public function test_report_flags_legacy_food_orders_without_immutable_cinema_anchor(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp nguồn cũ', 'address' => 'Test', 'city' => 'HCM']);
        $seller = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $food = FoodOrder::create(['sold_by' => $seller->id, 'total_price' => 25000, 'status' => 'completed']);

        $report = app(DataReconciliationService::class)->report();

        $this->assertSame(['count' => 1, 'ids' => [$food->id]],
            $report['issues']['food_orders_without_cinema_anchor']);
        $this->assertDatabaseHas('food_orders', ['id' => $food->id, 'order_id' => null, 'ticket_id' => null]);
    }

    public function test_report_reads_tables_inside_one_transaction(): void
    {
        $beforeLevel = DB::connection()->transactionLevel();
        $transactionLevels = [];
        DB::listen(function ($event) use (&$transactionLevels): void {
            if (str_contains($event->sql, 'invoices') || str_contains($event->sql, 'payments')) {
                $transactionLevels[] = $event->connection->transactionLevel();
            }
        });

        app(DataReconciliationService::class)->report();

        $this->assertNotEmpty($transactionLevels);
        $this->assertGreaterThan($beforeLevel, min($transactionLevels));
    }

    public function test_reconciliation_command_outputs_machine_readable_report_without_changes(): void
    {
        $this->assertSame(0, Artisan::call('cinema:reconcile', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('sqlite', $report['driver']);
        $this->assertSame(0, $report['counts']['orders']);
        $this->assertSame('0.00', $report['amounts']['paid_total']);
        $this->assertDatabaseCount('orders', 0);
    }
}
