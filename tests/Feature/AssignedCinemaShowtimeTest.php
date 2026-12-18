<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Room, Seat, Showtime, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignedCinemaShowtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_showtime_requires_an_available_room(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp bảo trì', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng bảo trì', 'type' => '2D', 'status' => 'maintenance']);
        $movie = Movie::create(['title' => 'Phim bảo trì', 'duration' => 90, 'status' => 'now_showing']);
        $start = now()->addDay()->startOfHour();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.showtimes.store'), [
                'movie_id' => $movie->id, 'room_id' => $room->id,
                'start_time' => $start->format('Y-m-d\TH:i'),
                'end_time' => $start->copy()->addHours(2)->format('Y-m-d\TH:i'),
                'base_price' => 80000, 'status' => 'active',
            ])->assertSessionHasErrors('room_id');
        $this->assertDatabaseCount('showtimes', 0);
    }

    public function test_active_showtime_must_cover_movie_duration(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp thời lượng', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim dài', 'duration' => 120, 'status' => 'now_showing']);
        $start = now()->addDay()->startOfHour();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.showtimes.store'), [
                'movie_id' => $movie->id, 'room_id' => $room->id,
                'start_time' => $start->format('Y-m-d\TH:i'),
                'end_time' => $start->copy()->addHour()->format('Y-m-d\TH:i'),
                'base_price' => 80000, 'status' => 'active',
            ])->assertSessionHasErrors('end_time');
        $this->assertDatabaseCount('showtimes', 0);
    }

    public function test_cancelled_showtime_does_not_reserve_the_room(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp tái sử dụng', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim thay thế', 'duration' => 90, 'status' => 'now_showing']);
        $start = now()->addDay()->startOfHour();
        Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => $start, 'end_time' => $start->copy()->addHours(2),
            'base_price' => 80000, 'status' => 'cancelled']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.showtimes.store'), [
                'movie_id' => $movie->id, 'room_id' => $room->id,
                'start_time' => $start->format('Y-m-d\TH:i'),
                'end_time' => $start->copy()->addHours(2)->format('Y-m-d\TH:i'),
                'base_price' => 80000, 'status' => 'active',
            ])->assertRedirect(route('admin.showtimes.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('showtimes', 2);
    }
    public function test_cloning_schedule_skips_a_room_that_entered_maintenance(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp sao chép', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim sao chép', 'duration' => 90, 'status' => 'now_showing']);
        $start = now()->addDay()->startOfHour();
        Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => $start, 'end_time' => $start->copy()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $room->update(['status' => 'maintenance']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.showtimes.clone-day'), [
                'movie_id' => $movie->id,
                'source_date' => $start->toDateString(),
                'target_date' => $start->copy()->addDay()->toDateString(),
            ])->assertRedirect()->assertSessionHas('warning');
        $this->assertDatabaseCount('showtimes', 1);
    }
    public function test_manager_only_sees_and_changes_showtimes_in_assigned_cinema(): void
    {
        $localCinema = Cinema::create(['name' => 'Rạp địa phương', 'address' => 'A', 'city' => 'HCM']);
        $remoteCinema = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $localRoom = Room::create(['cinema_id' => $localCinema->id, 'name' => 'Phòng địa phương', 'type' => '2D']);
        $remoteRoom = Room::create(['cinema_id' => $remoteCinema->id, 'name' => 'Phòng khác', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim phân quyền', 'duration' => 90, 'status' => 'now_showing']);
        $start = now()->addDay()->startOfHour();
        $local = Showtime::create(['movie_id' => $movie->id, 'room_id' => $localRoom->id,
            'start_time' => $start, 'end_time' => $start->copy()->addHours(2), 'base_price' => 80000, 'status' => 'active']);
        $remote = Showtime::create(['movie_id' => $movie->id, 'room_id' => $remoteRoom->id,
            'start_time' => $start, 'end_time' => $start->copy()->addHours(2), 'base_price' => 80000, 'status' => 'active']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $localCinema->id]);

        $this->actingAs($manager)->get(route('admin.showtimes.index', ['date' => $start->toDateString()]))
            ->assertOk()->assertViewHas('showtimes', fn ($page) => $page->total() === 1 && $page->first()->id === $local->id);
        $this->get(route('admin.showtimes.index', ['date' => $start->toDateString(), 'cinema_id' => $remoteCinema->id]))
            ->assertOk()->assertViewHas('showtimes', fn ($page) => $page->total() === 1 && $page->first()->id === $local->id);
        $this->get(route('admin.showtimes.schedule', ['date' => $start->toDateString(), 'movie_id' => $movie->id]))
            ->assertOk()->assertViewHas('showtimes', fn ($shows) => $shows->pluck('id')->all() === [$local->id]);
        $this->get(route('admin.showtimes.create'))->assertOk()
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('id')->all() === [$localRoom->id]);
        $this->get(route('admin.showtimes.edit', $remote))->assertForbidden();
        $this->put(route('admin.showtimes.update', $remote), [])->assertForbidden();
        $this->delete(route('admin.showtimes.destroy', $remote))->assertForbidden();
        $this->post(route('admin.showtimes.store'), [
            'movie_id' => $movie->id, 'room_id' => $remoteRoom->id,
            'start_time' => $start->copy()->addDay()->format('Y-m-d\TH:i'),
            'end_time' => $start->copy()->addDay()->addHours(2)->format('Y-m-d\TH:i'),
            'base_price' => 80000, 'status' => 'active',
        ])->assertSessionHasErrors('room_id');
        $this->post(route('admin.showtimes.clone-day'), [
            'movie_id' => $movie->id, 'source_date' => $start->toDateString(),
            'target_date' => $start->copy()->addDay()->toDateString(), 'room_id' => $remoteRoom->id,
        ])->assertSessionHasErrors('room_id');
        $this->post(route('admin.showtimes.refresh-schedule'), ['days' => 1])->assertForbidden();
        $this->assertDatabaseHas('showtimes', ['id' => $remote->id, 'room_id' => $remoteRoom->id]);
    }
}
