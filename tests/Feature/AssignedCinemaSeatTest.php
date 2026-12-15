<?php

namespace Tests\Feature;

use App\Models\{Cinema, Room, Seat, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignedCinemaSeatTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_cannot_read_or_mutate_seats_at_another_cinema(): void
    {
        $localCinema = Cinema::create(['name' => 'Rạp sở tại', 'address' => 'A', 'city' => 'HCM']);
        $remoteCinema = Cinema::create(['name' => 'Rạp ngoài', 'address' => 'B', 'city' => 'HCM']);
        $localRoom = Room::create(['cinema_id' => $localCinema->id, 'name' => 'Phòng nhà', 'type' => '2D']);
        $remoteRoom = Room::create(['cinema_id' => $remoteCinema->id, 'name' => 'Phòng ngoài', 'type' => '2D']);
        $localSeat = Seat::create(['room_id' => $localRoom->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $remoteSeat = Seat::create(['room_id' => $remoteRoom->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $localCinema->id]);

        $this->actingAs($manager)->get(route('admin.seats.index', ['cinema_id' => $remoteCinema->id]))
            ->assertOk()->assertViewHas('cinemas', fn ($cinemas) => $cinemas->pluck('id')->all() === [$localCinema->id]);
        $this->get(route('admin.seats.edit', $remoteSeat))->assertForbidden();
        $this->get(route('admin.seats.data', $remoteRoom))->assertForbidden();
        $this->get(route('admin.seats.rooms-by-cinema', $remoteCinema))->assertForbidden();
        $this->patch(route('admin.seats.bulk-update'), ['seats' => [
            ['id' => $remoteSeat->id, 'extra_price' => 50000],
        ]])->assertForbidden();
        $this->delete(route('admin.seats.bulk-delete'), ['seat_ids' => [$remoteSeat->id]])->assertForbidden();
        $this->post(route('admin.seats.store'), [
            'cinema_id' => $remoteCinema->id, 'room_id' => $remoteRoom->id,
            'seat_row' => 'A', 'seat_number' => 2, 'seat_type' => 'normal',
            'extra_price' => 0, 'status' => 1,
        ])->assertSessionHasErrors('cinema_id');
        $this->post(route('admin.seats.apply-all', $localRoom), ['confirm_apply_all' => 1])->assertForbidden();
        $this->assertDatabaseHas('seats', ['id' => $remoteSeat->id, 'extra_price' => 0]);
        $this->assertDatabaseHas('seats', ['id' => $localSeat->id]);
    }
}
