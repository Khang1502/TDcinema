<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Invoice, Movie, Order, Payment, Room, Seat, Showtime, Ticket, User};
use App\Services\OrderBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_does_not_count_a_one_cent_rounding_difference_as_an_amount_mismatch(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $cinema = Cinema::create(['name' => 'Rạp đối soát', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đối soát', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 575000, 'status' => 'active',
        ]);

        foreach ([1 => 575000.01, 2 => 575000.02] as $number => $paid) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
            $ticket = Ticket::create([
                'user_id' => $customer->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
                'price' => 575000, 'status' => 'confirmed', 'qr_code' => "LEGACY-{$number}", 'booked_at' => now(),
            ]);
            Payment::create(['ticket_id' => $ticket->id, 'amount' => $paid,
                'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
            Invoice::create(['user_id' => $customer->id, 'ticket_id' => $ticket->id,
                'invoice_code' => "INV-LEGACY-{$number}", 'total_amount' => 575000]);
        }

        $summary = app(OrderBackfillService::class)->run(false);

        $this->assertSame(2, $summary['orders_created']);
        $this->assertSame(1, $summary['amount_mismatches']);
        $this->assertSame('1150000.03', $summary['paid_amount_before']);
        $this->assertSame('1150000.03', $summary['paid_amount_after']);
    }

    public function test_backfill_groups_legacy_tickets_and_food_without_double_counting_online_combo(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $cinema = Cinema::create(['name' => 'Legacy cinema', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Legacy movie', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 50000, 'status' => 'active',
        ]);
        $tickets = collect([1, 2])->map(function (int $number) use ($customer, $room, $showtime) {
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
            $ticket = Ticket::create([
                'user_id' => $customer->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
                'price' => 50000, 'status' => 'confirmed', 'qr_code' => 'WEB-LEGACY-ONE', 'booked_at' => now(),
            ]);
            Payment::create(['ticket_id' => $ticket->id, 'amount' => 75000,
                'method' => 'momo', 'status' => 'paid', 'paid_at' => now()]);

            return $ticket;
        });
        Invoice::create(['user_id' => $customer->id, 'ticket_id' => $tickets->first()->id,
            'invoice_code' => 'INV-LEGACY-ONE', 'total_amount' => 150000]);
        $food = FoodItem::create(['name' => 'Combo cũ', 'price' => 50000, 'status' => 'available']);
        $combo = FoodOrder::create(['user_id' => $customer->id, 'ticket_id' => $tickets->first()->id,
            'total_price' => 50000, 'pickup_code' => 'FOLD1', 'status' => 'completed']);
        $combo->items()->create(['food_item_id' => $food->id, 'quantity' => 1, 'price' => 50000]);
        $standalone = FoodOrder::create(['user_id' => null, 'ticket_id' => null,
            'total_price' => 20000, 'pickup_code' => 'FOLD2', 'status' => 'completed']);
        Payment::create(['food_order_id' => $standalone->id, 'amount' => 20000,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);

        $dryRun = app(OrderBackfillService::class)->run(true);
        $this->assertSame('counts-only', $dryRun['preview']);
        $this->assertArrayNotHasKey('amount_mismatches', $dryRun);
        $this->artisan('cinema:backfill-orders', ['--dry-run' => true])->assertExitCode(0);
        $this->assertDatabaseCount('orders', 0);
        $this->artisan('cinema:backfill-orders')->assertExitCode(0);

        $this->assertDatabaseCount('orders', 2);
        $booking = Order::where('legacy_ticket_code', 'WEB-LEGACY-ONE')->firstOrFail();
        $this->assertEquals(150000, $booking->total_amount);
        $this->assertSame('FOLD1', $booking->legacy_food_code);
        $this->assertSame($booking->id, $combo->fresh()->order_id);
        $this->assertSame($booking->qr_token, $combo->fresh()->pickup_code);
        $this->assertSame(1, $booking->tickets()->distinct()->count('qr_code'));
        $this->assertSame($booking->qr_token, $tickets->first()->fresh()->qr_code);
        $this->assertSame($booking->id, Invoice::first()->order_id);
        $this->assertSame(2, $booking->payments()->count());
        $this->assertSame('FOLD2', $standalone->fresh()->order->legacy_food_code);
        $this->assertEquals(170000, Payment::where('status', 'paid')->sum('amount'));

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.tickets.index', ['q' => 'WEB-LEGACY-ONE']))
            ->assertViewHas('tickets', fn ($rows) => $rows->contains('id', $tickets->first()->id));
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'q' => 'FOLD2']))
            ->assertViewHas('orders', fn ($rows) => $rows->contains('id', $standalone->id));

        $this->artisan('cinema:backfill-orders')->assertExitCode(0);
        $this->assertDatabaseCount('orders', 2);
    }
}
