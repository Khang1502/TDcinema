<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Room;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExtendCurrentMovieScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function room(): Room
    {
        $cinema = Cinema::create(['name' => 'Rạp thử lịch', 'address' => 'A', 'city' => 'Hà Nội', 'status' => 'active']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'status' => 'active', 'total_seats' => 1]);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1, 'seat_type' => 'normal', 'status' => 1]);
        return $room;
    }

    private function movie(string $title, string $status = 'now_showing', int $duration = 90): Movie
    {
        return Movie::create(['title' => $title, 'status' => $status, 'duration' => $duration]);
    }

    private function show(Movie $movie, Room $room, string $start): Showtime
    {
        return Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => $start, 'end_time' => \Carbon\Carbon::parse($start)->addMinutes($movie->duration),
            'base_price' => 80000, 'status' => 'active',
        ]);
    }

    public function test_reuses_empty_show_without_changing_booked_ticket_or_creating_room_conflicts(): void
    {
        $room = $this->room();
        $first = $this->movie('Phim đang chiếu 1');
        $second = $this->movie('Phim đang chiếu 2', 'now_showing', 120);
        $third = $this->movie('Phim đang chiếu 3');
        $old = $this->movie('Phim ngừng chiếu', 'inactive');
        $booked = $this->show($first, $room, '2027-06-15 09:00:00');
        $this->show($third, $room, '2027-06-15 12:45:00');
        $unused = $this->show($old, $room, '2027-06-15 16:30:00');
        $ticket = Ticket::create([
            'user_id' => User::factory()->create()->id, 'showtime_id' => $booked->id,
            'seat_id' => $room->seats()->first()->id, 'price' => 80000,
            'qr_code' => 'KEEP-SCHEDULE-TICKET', 'status' => 'confirmed', 'booked_at' => now(),
        ]);

        $this->artisan('movies:extend-current-schedule', ['--from' => '2027-06-15', '--to' => '2027-06-15'])->assertSuccessful();
        $this->assertEquals($second->id, $unused->fresh()->movie_id);
        $this->assertSame('2027-06-15 18:30:00', $unused->fresh()->end_time->format('Y-m-d H:i:s'));
        $this->assertEquals($first->id, $booked->fresh()->movie_id);
        $this->assertSame('KEEP-SCHEDULE-TICKET', $ticket->fresh()->qr_code);
        $this->assertDatabaseCount('showtimes', 3);

        $this->artisan('movies:extend-current-schedule', ['--from' => '2027-06-15', '--to' => '2027-06-15'])->assertSuccessful();
        $this->assertDatabaseCount('showtimes', 3);
        $this->assertEquals($second->id, $unused->fresh()->movie_id);
    }

    public function test_creates_missing_daily_slots_when_no_existing_showtimes_are_available(): void
    {
        $room = $this->room();
        $this->movie('Phim A', 'now_showing', 90);
        $this->movie('Phim B', 'now_showing', 100);

        $this->artisan('movies:extend-current-schedule', ['--from' => '2027-06-15', '--to' => '2027-06-15'])->assertSuccessful();
        $shows = Showtime::where('room_id', $room->id)->orderBy('start_time')->get();
        $this->assertCount(2, $shows);
        $this->assertSame(2, $shows->pluck('movie_id')->unique()->count());
        $this->assertTrue($shows[0]->end_time->copy()->addMinutes(15)->lte($shows[1]->start_time));
        $this->assertTrue($shows->every(fn ($show) => $show->source === 'local_schedule'));
    }
}
