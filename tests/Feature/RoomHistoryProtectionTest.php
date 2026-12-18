<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Payment, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class RoomHistoryProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_rejects_deleting_seat_referenced_by_a_ticket(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp khóa FK', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $movie = Movie::create(['title' => 'Phim khóa FK', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 70000]);
        Ticket::create(['showtime_id' => $show->id, 'seat_id' => $seat->id, 'price' => 70000,
            'status' => 'confirmed', 'booked_at' => now()]);

        $this->expectException(QueryException::class);
        DB::table('seats')->where('id', $seat->id)->delete();
    }

    public function test_empty_room_and_cinema_can_be_removed_without_leaving_orphan_seats(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $cinema = Cinema::create(['name' => 'Rạp trống', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng trống', 'type' => '2D']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $this->delete(route('admin.rooms.destroy', $room))->assertRedirect();
        $this->assertDatabaseMissing('rooms', ['id' => $room->id]);
        $this->assertDatabaseMissing('seats', ['id' => $seat->id]);

        $second = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng còn lại', 'type' => '2D']);
        Seat::create(['room_id' => $second->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $this->delete(route('admin.cinemas.destroy', $cinema))->assertRedirect();
        $this->assertDatabaseMissing('cinemas', ['id' => $cinema->id]);
    }

    public function test_editing_room_capacity_in_both_admin_flows_keeps_ticket_and_seat_identity(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cinema = Cinema::create(['name' => 'Rạp giữ lịch sử', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A', 'type' => '2D', 'total_seats' => 2]);
        $a1 = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1, 'seat_type' => 'vip', 'extra_price' => 20000]);
        $a2 = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $movie = Movie::create(['title' => 'Phim giữ lịch sử', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 70000, 'status' => 'active']);
        $ticket = Ticket::create(['showtime_id' => $show->id, 'seat_id' => $a1->id,
            'price' => 90000, 'status' => 'confirmed', 'booked_at' => now()]);
        $payment = Payment::create(['ticket_id' => $ticket->id, 'amount' => 90000, 'method' => 'cash', 'status' => 'paid']);

        $this->actingAs($admin)->put(route('admin.rooms.update', $room), [
            'cinema_id' => $cinema->id, 'name' => 'Phòng A mới', 'type' => '2D', 'total_seats' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'seat_id' => $a1->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'ticket_id' => $ticket->id]);
        $this->assertDatabaseHas('seats', ['id' => $a1->id, 'seat_type' => 'vip', 'extra_price' => 20000]);
        $this->assertDatabaseHas('seats', ['id' => $a2->id, 'status' => 0]);

        $this->put(route('admin.cinemas.rooms.update', [$cinema, $room]), [
            'name' => 'Phòng A mới', 'type' => '2D', 'total_seats' => 3,
        ])->assertRedirect();
        $this->assertDatabaseHas('seats', ['id' => $a1->id, 'seat_type' => 'vip', 'status' => 1]);
        $this->assertDatabaseHas('seats', ['id' => $a2->id, 'status' => 1]);
        $this->assertDatabaseHas('seats', ['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 3]);
        $this->assertDatabaseCount('tickets', 1);
        $this->delete(route('admin.rooms.destroy', $room))->assertSessionHasErrors('status');
        $show->update(['status' => 'cancelled']);
        $this->delete(route('admin.rooms.destroy', $room))->assertRedirect();
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'inactive']);
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);

        $otherCinema = Cinema::create(['name' => 'Rạp khác', 'address' => 'Test', 'city' => 'HCM']);
        $this->put(route('admin.rooms.update', $room), [
            'cinema_id' => $otherCinema->id, 'name' => 'Phòng A mới', 'type' => '2D', 'total_seats' => 3,
        ])->assertSessionHasErrors('cinema_id');
    }

    public function test_room_cannot_remove_a_seat_sold_for_an_upcoming_showtime(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $cinema = Cinema::create(['name' => 'Rạp có vé tương lai', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'total_seats' => 2]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $movie = Movie::create(['title' => 'Phim tương lai', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 70000]);
        $ticket = Ticket::create(['showtime_id' => $show->id, 'seat_id' => $seat->id,
            'price' => 70000, 'status' => 'confirmed', 'booked_at' => now()]);
        $this->put(route('admin.rooms.update', $room), [
            'cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'total_seats' => 1,
        ])->assertSessionHasErrors('total_seats');
        $this->assertSame(2, (int) $room->fresh()->total_seats);
        $this->assertSame(1, (int) $seat->fresh()->status);
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_room_cannot_remove_a_seat_currently_held_online(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $cinema = Cinema::create(['name' => 'Rạp giữ ghế', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'total_seats' => 2]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 2]);
        $movie = Movie::create(['title' => 'Phim giữ ghế', 'duration' => 90, 'status' => 'now_showing']);
        $show = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 70000]);
        Cache::put("booking-hold:{$show->id}:A2", ['expires_at' => now()->addMinutes(5)->timestamp], now()->addMinutes(5));
        $this->put(route('admin.rooms.update', $room), [
            'cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'total_seats' => 1,
        ])->assertSessionHasErrors('total_seats');
        $this->assertSame(2, (int) $room->fresh()->total_seats);
        $this->assertSame(1, (int) $seat->fresh()->status);
    }
}
