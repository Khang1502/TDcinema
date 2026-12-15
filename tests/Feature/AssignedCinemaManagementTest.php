<?php

namespace Tests\Feature;

use App\Models\{Cinema, Room, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignedCinemaManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_only_manages_assigned_cinema_and_its_nested_rooms(): void
    {
        $local = Cinema::create(['name' => 'Rạp của quản lý', 'address' => 'A', 'city' => 'HCM']);
        $remote = Cinema::create(['name' => 'Rạp không được giao', 'address' => 'B', 'city' => 'HCM']);
        $remoteRoom = Room::create(['cinema_id' => $remote->id, 'name' => 'Phòng ngoài', 'type' => '2D']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $local->id]);

        $this->actingAs($manager)->get(route('admin.cinemas.index'))->assertOk()
            ->assertViewHas('cinemas', fn ($page) => $page->total() === 1 && $page->first()->id === $local->id);
        $this->get(route('admin.cinemas.create'))->assertForbidden();
        $this->post(route('admin.cinemas.store'), [])->assertForbidden();
        $this->get(route('admin.cinemas.edit', $remote))->assertForbidden();
        $this->put(route('admin.cinemas.update', $remote), [])->assertForbidden();
        $this->delete(route('admin.cinemas.destroy', $remote))->assertForbidden();
        $this->post(route('admin.cinemas.rooms.store', $remote), [
            'name' => 'Phòng trái quyền', 'type' => '2D', 'total_seats' => 0,
        ])->assertForbidden();
        $this->put(route('admin.cinemas.rooms.update', [$remote, $remoteRoom]), [])->assertForbidden();
        $this->delete(route('admin.cinemas.rooms.destroy', [$remote, $remoteRoom]))->assertForbidden();
        $this->assertDatabaseHas('rooms', ['id' => $remoteRoom->id, 'name' => 'Phòng ngoài']);
    }
}
