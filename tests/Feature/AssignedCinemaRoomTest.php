<?php

namespace Tests\Feature;

use App\Models\{Cinema, Room, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignedCinemaRoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_cannot_manage_rooms_in_another_cinema(): void
    {
        $localCinema = Cinema::create(['name' => 'Rạp tại chỗ', 'address' => 'A', 'city' => 'HCM']);
        $remoteCinema = Cinema::create(['name' => 'Rạp ở xa', 'address' => 'B', 'city' => 'HCM']);
        $localRoom = Room::create(['cinema_id' => $localCinema->id, 'name' => 'Phòng tại chỗ', 'type' => '2D']);
        $remoteRoom = Room::create(['cinema_id' => $remoteCinema->id, 'name' => 'Phòng ở xa', 'type' => '2D']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $localCinema->id]);

        $this->actingAs($manager)->get(route('admin.rooms.index'))->assertOk()
            ->assertViewHas('rooms', fn ($page) => $page->total() === 1 && $page->first()->id === $localRoom->id);
        $this->get(route('admin.rooms.create'))->assertOk()
            ->assertViewHas('cinemas', fn ($cinemas) => $cinemas->pluck('id')->all() === [$localCinema->id]);
        $this->get(route('admin.rooms.edit', $remoteRoom))->assertForbidden();
        $this->put(route('admin.rooms.update', $remoteRoom), [])->assertForbidden();
        $this->delete(route('admin.rooms.destroy', $remoteRoom))->assertForbidden();
        $this->post(route('admin.rooms.store'), [
            'cinema_id' => $remoteCinema->id, 'name' => 'Phòng trái quyền', 'type' => '2D', 'total_seats' => 0,
        ])->assertSessionHasErrors('cinema_id');
        $this->assertDatabaseHas('rooms', ['id' => $remoteRoom->id, 'name' => 'Phòng ở xa']);
    }
}
