<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Room, Seat, Showtime, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminShowtimePastGuardTest extends TestCase
{
    use RefreshDatabase;

    private function schedule(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp kiểm tra ngày', 'address' => 'Test',
            'city' => 'HCM', 'status' => 'active']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1',
            'type' => '2D', 'status' => 'active']);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim kiểm tra ngày', 'duration' => 90,
            'status' => 'now_showing']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        return [$movie, $room];
    }

    private function payload(Movie $movie, Room $room, string $start): array
    {
        return ['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => $start, 'end_time' => \Carbon\Carbon::parse($start)->addHours(2)->format('Y-m-d\TH:i'),
            'base_price' => 80000, 'status' => 'active'];
    }

    public function test_new_showtime_cannot_start_on_a_past_day_or_earlier_today(): void
    {
        [$movie, $room] = $this->schedule();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 14:00:00'));
        foreach (['2026-12-17T18:00', '2026-12-18T13:00'] as $start) {
            $this->post(route('admin.showtimes.store', $this->payload($movie, $room, $start)))
                ->assertSessionHasErrors('start_time');
        }
        $this->assertDatabaseCount('showtimes', 0);
        $this->post(route('admin.showtimes.store', $this->payload($movie, $room, '2026-12-18T16:00')))
            ->assertSessionHas('success');
        $this->assertDatabaseCount('showtimes', 1);
    }

    public function test_copy_day_rejects_past_target_and_skips_elapsed_hours_today(): void
    {
        [$movie, $room] = $this->schedule();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 14:00:00'));
        Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => '2026-12-19 09:00:00', 'end_time' => '2026-12-19 11:00:00',
            'base_price' => 80000, 'status' => 'active']);
        $form = ['movie_id' => $movie->id, 'source_date' => '2026-12-19'];
        $this->post(route('admin.showtimes.clone-day'), $form + ['target_date' => '2026-12-17'])
            ->assertSessionHasErrors('target_date');
        $this->post(route('admin.showtimes.clone-day'), $form + ['target_date' => '2026-12-18'])
            ->assertSessionHas('warning');
        $this->assertDatabaseCount('showtimes', 1);
    }

    public function test_past_showtime_can_be_cancelled_without_changing_its_time(): void
    {
        [$movie, $room] = $this->schedule();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 14:00:00'));
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => '2026-12-17 09:00:00', 'end_time' => '2026-12-17 11:00:00',
            'base_price' => 80000, 'status' => 'active']);
        $this->put(route('admin.showtimes.update', $showtime),
            array_replace($this->payload($movie, $room, '2026-12-17T09:00'), ['status' => 'cancelled']))
            ->assertSessionHas('success');
        $this->assertSame('cancelled', $showtime->fresh()->status);
    }
}
