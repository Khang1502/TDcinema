<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodOrder, Movie, Payment, Room, Seat, Showtime, Ticket, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerAccountFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_open_each_profile_feature(): void
    {
        $user = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user)->get('/account/notifications')
            ->assertOk()->assertSee('Thông báo của bạn');
        $this->actingAs($user)->get('/account/gifts')
            ->assertOk()->assertSee('Quà tặng thành viên');
        $this->actingAs($user)->get('/account/policy')
            ->assertOk()->assertSee('Chính sách thành viên');
    }

    public function test_customer_can_mark_account_notifications_as_read(): void
    {
        $user = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user)->post('/account/notifications/read')
            ->assertRedirect('/account/notifications')
            ->assertSessionHas('account.notifications_read_at');
    }

    public function test_showtime_reminders_only_appear_within_two_hours_before_start(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00'));

        try {
            $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
            $cinema = Cinema::create(['name' => 'TD Cinema Test', 'address' => 'Test', 'city' => 'HCM']);
            $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
            $movie = Movie::create(['title' => 'Phim nhắc lịch', 'duration' => 90, 'status' => 'now_showing']);
            $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);

            $tickets = [];
            foreach ([
                'started' => now()->subSecond(),
                'at_start' => now(),
                'within_window' => now()->addMinutes(90),
                'at_two_hours' => now()->addHours(2),
                'too_early' => now()->addHours(2)->addSecond(),
            ] as $key => $start) {
                $showtime = Showtime::create([
                    'movie_id' => $movie->id,
                    'room_id' => $room->id,
                    'start_time' => $start,
                    'end_time' => $start->copy()->addMinutes(90),
                    'base_price' => 80000,
                    'status' => 'active',
                ]);
                $tickets[$key] = Ticket::create([
                    'user_id' => $user->id,
                    'showtime_id' => $showtime->id,
                    'seat_id' => $seat->id,
                    'price' => 80000,
                    'status' => 'confirmed',
                    'booked_at' => now(),
                ]);
            }

            $expectedIds = [$tickets['within_window']->id, $tickets['at_two_hours']->id];
            sort($expectedIds);

            $this->actingAs($user)->get(route('customer.notifications'))
                ->assertOk()
                ->assertViewHas('upcomingTickets', function ($upcomingTickets) use ($expectedIds) {
                    $actualIds = $upcomingTickets->modelKeys();
                    sort($actualIds);

                    return $actualIds === $expectedIds;
                });
        } finally {
            $this->travelBack();
        }
    }

    public function test_customer_is_notified_when_unchecked_ticket_expires_after_showtime(): void
    {
        $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'TD Cinema Test', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đã chiếu xong', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->subHours(3), 'end_time' => now()->subHour(),
            'base_price' => 80000, 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create(['user_id' => $user->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()->subDay()]);
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 80000, 'method' => 'cash', 'status' => 'paid']);

        $this->actingAs($user)->get(route('customer.notifications'))->assertOk()
            ->assertSee('Vé xem Phim đã chiếu xong đã bị hủy vì quá hạn suất chiếu')
            ->assertSee('Vé không còn hiệu lực check-in.');
        $this->assertSame('no_show', $ticket->fresh()->status);
        $this->assertSame(Ticket::EXPIRED_REASON, $ticket->fresh()->cancellation_reason);
        $this->actingAs($user)->get(route('customer.tickets'))->assertOk()
            ->assertSee('Đã hủy · Quá hạn suất chiếu');
        $this->assertSame(0, app(\App\Services\TicketExpiryService::class)->expireOverdue($ticket->id));
    }

    public function test_ticket_history_uses_compact_vietnamese_pagination(): void
    {
        $user = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $cinema = Cinema::create([
            'name' => 'TD Cinema Test',
            'address' => '01 Đường Điện Ảnh',
            'city' => 'TP.HCM',
            'status' => 'active',
        ]);
        $room = Room::create([
            'cinema_id' => $cinema->id,
            'name' => 'Phòng 01',
            'type' => '2D',
            'status' => 'active',
        ]);
        $movie = Movie::create([
            'title' => 'Phim phân trang',
            'duration' => 100,
            'status' => 'now_showing',
        ]);
        $showtime = Showtime::create([
            'movie_id' => $movie->id,
            'room_id' => $room->id,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addMinutes(100),
            'base_price' => 90000,
            'status' => 'active',
        ]);

        foreach (range(1, 7) as $number) {
            $seat = Seat::create([
                'room_id' => $room->id,
                'seat_row' => 'A',
                'seat_number' => $number,
            ]);
            Ticket::create([
                'user_id' => $user->id,
                'showtime_id' => $showtime->id,
                'seat_id' => $seat->id,
                'price' => 90000,
                'status' => 'confirmed',
                'qr_code' => $number >= 6 ? 'BOOKING-SHARED' : null,
                'booked_at' => now()->subMinutes($number),
            ]);
        }

        $this->actingAs($user)->get(route('customer.tickets'))
            ->assertOk()
            ->assertViewHas('bookings', fn ($bookings) => $bookings->total() === 6)
            ->assertSee('2 vé · Ghế:')
            ->assertSee('Mã check-in chung:')
            ->assertSee('ticket-pagination', false)
            ->assertSee('Hiển thị')
            ->assertSee('trong tổng số')
            ->assertSee('aria-label="Trang sau"', false)
            ->assertDontSee('Showing');
    }

    public function test_ticket_checkin_modal_contains_each_active_food_pickup_code(): void
    {
        $user = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $cinema = Cinema::create(['name' => 'TD Cinema Test', 'address' => 'Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim test', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active',
        ]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $ticket = Ticket::create([
            'user_id' => $user->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'price' => 80000, 'status' => 'confirmed', 'qr_code' => 'BOOKING-WITH-FOOD', 'booked_at' => now(),
        ]);
        FoodOrder::create(['user_id' => $user->id, 'ticket_id' => $ticket->id,
            'pickup_code' => 'FPOP01', 'total_price' => 35000, 'status' => 'completed']);
        FoodOrder::create(['user_id' => $user->id, 'ticket_id' => $ticket->id,
            'pickup_code' => 'FPOP02', 'total_price' => 35000, 'status' => 'completed', 'fulfilled_at' => now()]);
        $legacyFood = FoodOrder::create(['user_id' => $user->id, 'ticket_id' => $ticket->id,
            'pickup_code' => null, 'total_price' => 35000, 'status' => 'completed']);
        FoodOrder::create(['user_id' => $user->id, 'ticket_id' => $ticket->id,
            'pickup_code' => 'FCANCEL', 'total_price' => 35000, 'status' => 'cancelled']);

        $response = $this->actingAs($user)->get(route('customer.tickets'));
        $response->assertOk()->assertSee('Mã nhận bắp nước')->assertSee('id="modalFoodOrders"', false);
        preg_match('/data-food-orders="([^"]*)"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches);
        $orders = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['FPOP01', 'FPOP02', '#'.$legacyFood->id], array_column($orders, 'code'));
        $this->assertSame([false, true, false], array_column($orders, 'received'));
        foreach ($orders as $order) {
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $order['qr']);
            $this->assertStringContainsString('<svg', base64_decode(substr($order['qr'], strlen('data:image/svg+xml;base64,'))));
        }
        $this->assertNotSame($orders[0]['qr'], $orders[1]['qr']);
    }
}
