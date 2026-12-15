<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Payment, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_seed_keeps_existing_sales_and_does_not_add_demo_sales(): void
    {
        $user = User::factory()->create(['email' => 'existing@example.com']);
        $cinema = Cinema::create(['name' => 'Rạp có dữ liệu thật', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $movie = Movie::create(['title' => 'Phim đã bán vé', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 80000]);
        $ticket = Ticket::create(['user_id' => $user->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000,
            'method' => 'cash', 'status' => 'paid']);

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'seat_id' => $seat->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'ticket_id' => $ticket->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'existing@example.com']);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('cinemas', 1);
        $this->assertDatabaseCount('movies', 1);
    }
}
