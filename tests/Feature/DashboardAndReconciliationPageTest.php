<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Payment, Room, Seat, Showtime, Ticket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAndReconciliationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_dashboard_routes_open_existing_working_sections(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'staff']))
            ->get(route('staff.dashboard'))->assertRedirect(route('admin.dashboard'));

        $this->actingAs(User::factory()->create(['role' => 'manager']))
            ->get(route('manager.dashboard'))->assertRedirect(route('admin.dashboard'));

        $this->actingAs(User::factory()->create(['role' => 'customer']))
            ->get(route('customer.dashboard'))->assertOk()
            ->assertSee('Tổng quan tài khoản')
            ->assertSee('Bạn chưa có vé sắp chiếu.');
    }

    public function test_only_authorized_administrators_can_open_read_only_data_reconciliation(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.data-integrity.index'))->assertOk()
            ->assertSee('Đối soát dữ liệu')
            ->assertSee('Không có đơn lệch quá 0,01 đ.');

        $this->actingAs(User::factory()->create(['role' => 'staff']))
            ->get(route('admin.data-integrity.index'))->assertForbidden();
    }

    public function test_customer_dashboard_shows_nearest_paid_upcoming_ticket(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $cinema = Cinema::create(['name' => 'TD Cinema Test', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim sắp chiếu', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addMinutes(90),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['user_id' => $user->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);

        $this->actingAs($user)->get(route('customer.dashboard'))
            ->assertOk()->assertSee('Phim sắp chiếu')->assertSee('TD Cinema Test')
            ->assertSee('Vé đã mua')->assertSee('Ghế A1');
    }
}
