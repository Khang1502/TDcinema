<?php

namespace Tests\Feature;

use App\Models\{CashierShiftAssignment, Cinema, Movie, Promotion, Room, Seat, Showtime, User};
use App\Services\TicketPricingService;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBusinessConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private function cinema(string $name = 'Rạp kiểm thử'): Cinema
    {
        return Cinema::create(['name' => $name, 'address' => 'Địa chỉ', 'city' => 'HCM', 'status' => 'active']);
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_user_forms_keep_active_cinemas_selectable(): void
    {
        $this->admin();
        $active = $this->cinema('Rạp đang hoạt động');
        $inactive = $this->cinema('Rạp ngừng hoạt động');
        $inactive->update(['status' => 'inactive']);
        $user = User::factory()->create(['role' => 'staff', 'cinema_id' => $active->id]);

        foreach ([route('admin.users.create'), route('admin.users.edit', $user)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            preg_match('/<option[^>]*value="'. $active->id .'"[^>]*>/', $html, $activeOption);
            preg_match('/<option[^>]*value="'. $inactive->id .'"[^>]*>/', $html, $inactiveOption);

            $this->assertNotEmpty($activeOption);
            $this->assertStringNotContainsString('disabled', $activeOption[0]);
            $this->assertStringContainsString('disabled', $inactiveOption[0]);
        }
    }

    public function test_operating_users_need_an_active_cinema_and_a_unique_phone(): void
    {
        $this->admin();
        $cinema = $this->cinema();
        $inactive = $this->cinema('Rạp đóng');
        $inactive->update(['status' => 'inactive']);
        $existing = User::factory()->create(['phone' => '0901234567']);
        $base = ['name' => 'Nhân viên thử', 'email' => 'staff-test@example.test',
            'role' => 'staff', 'status' => 'active', 'password' => 'password123',
            'password_confirmation' => 'password123'];

        $this->post(route('admin.users.store'), $base)->assertSessionHasErrors('cinema_id');
        $this->post(route('admin.users.store'), $base + ['cinema_id' => $inactive->id])
            ->assertSessionHasErrors('cinema_id');
        $this->post(route('admin.users.store'), $base + ['cinema_id' => $cinema->id,
            'phone' => $existing->phone])->assertSessionHasErrors('phone');
        $this->post(route('admin.users.store'), $base + ['cinema_id' => $cinema->id,
            'birthday' => now()->addDay()->toDateString()])->assertSessionHasErrors('birthday');
    }

    public function test_shift_cannot_be_created_after_its_end_or_joined_outside_its_window(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 14:00:00'));
        $cinema = $this->cinema();
        $this->admin();
        $payload = ['cinema_id' => $cinema->id, 'shift_date' => now()->toDateString(),
            'start_time' => '08:00', 'end_time' => '12:00'];
        $this->post(route('admin.cashier-shifts.assignments.store'), $payload)
            ->assertSessionHasErrors('end_time');

        $slot = CashierShiftAssignment::create(['cinema_id' => $cinema->id,
            'assigned_by' => auth()->id(), 'shift_date' => now()->toDateString(),
            'start_time' => '08:00', 'end_time' => '12:00']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $this->actingAs($staff)->post(route('admin.cashier-shifts.join'), [
            'assignment_id' => $slot->id, 'opening_cash' => 0,
        ])->assertSessionHasErrors('assignment_id');
    }

    public function test_bulk_seats_reject_invalid_row_and_range(): void
    {
        $this->admin();
        $room = Room::create(['cinema_id' => $this->cinema()->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        foreach ([
            ['row_label' => 'ABCDE', 'from' => 1, 'to' => 2],
            ['row_label' => 'A', 'from' => 5, 'to' => 2],
            ['row_label' => 'A', 'from' => 1, 'to' => 300],
        ] as $row) {
            $this->postJson(route('admin.seats.bulk-add', $room), ['rows' => [$row]])
                ->assertUnprocessable();
        }
        $this->assertDatabaseCount('seats', 0);
        for ($number = 1; $number <= 200; $number++) {
            Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number]);
        }
        $this->postJson(route('admin.seats.bulk-add', $room), ['rows' => [
            ['row_label' => 'B', 'from' => 1, 'to' => 100],
        ]])->assertUnprocessable();
        $this->assertSame(200, Seat::where('room_id', $room->id)->count());
    }

    public function test_rooms_need_distinct_names_and_seats_before_scheduling(): void
    {
        $this->admin();
        $cinema = $this->cinema();
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        $this->post(route('admin.rooms.store'), ['cinema_id' => $cinema->id,
            'name' => 'Phòng A', 'type' => '2D', 'status' => 'active'])
            ->assertSessionHasErrors('name');
        $movie = Movie::create(['title' => 'Phim thử', 'duration' => 90, 'status' => 'now_showing']);
        $this->post(route('admin.showtimes.store'), ['movie_id' => $movie->id,
            'room_id' => $room->id, 'start_time' => now()->addDay()->format('Y-m-d\TH:i'),
            'end_time' => now()->addDay()->addHours(2)->format('Y-m-d\TH:i'),
            'base_price' => 80000, 'status' => 'active'])->assertSessionHasErrors('room_id');
    }

    public function test_admin_prices_cannot_exceed_their_storage_range(): void
    {
        $this->admin();
        $this->post(route('admin.foods.store'), ['name' => 'Bắp thử',
            'price' => '100000000', 'status' => 'available'])->assertSessionHasErrors('price');
        $cinema = $this->cinema();
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        $movie = Movie::create(['title' => 'Phim thử', 'duration' => 90, 'status' => 'now_showing']);
        $this->post(route('admin.showtimes.store'), ['movie_id' => $movie->id,
            'room_id' => $room->id, 'start_time' => now()->addDay()->format('Y-m-d\TH:i'),
            'end_time' => now()->addDay()->addHours(2)->format('Y-m-d\TH:i'),
            'base_price' => '100000000', 'status' => 'active'])->assertSessionHasErrors('base_price');
    }

    public function test_movie_rating_requires_votes_and_duration_is_bounded(): void
    {
        $this->admin();
        $this->post(route('admin.movies.store'), ['title' => 'Phim thử', 'duration' => 10000,
            'status' => 'upcoming', 'rating_avg' => 4.5, 'review_count' => 0])
            ->assertSessionHasErrors('duration');
        $this->post(route('admin.movies.store'), ['title' => 'Phim thử', 'duration' => 90,
            'status' => 'upcoming', 'rating_avg' => 4.5, 'review_count' => 0])
            ->assertSessionHasErrors('rating_avg');
    }

    public function test_promotion_codes_are_normalized_before_storage(): void
    {
        $this->admin();
        $this->post(route('admin.promotions.store'), [
            'name' => 'Ưu đãi thử', 'code' => '  summer25  ', 'type' => 'fixed',
            'value' => 10000, 'status' => 'active', 'start_date' => today()->toDateString(),
            'end_date' => today()->addDays(2)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('SUMMER25', Promotion::sole()->code);
        $this->post(route('admin.promotions.store'), [
            'name' => 'Ưu đãi lỗi', 'code' => 'BAD CODE', 'type' => 'fixed',
            'value' => 10000, 'status' => 'active', 'start_date' => today()->toDateString(),
            'end_date' => today()->addDays(2)->toDateString(),
        ])->assertSessionHasErrors('code');
    }

    public function test_disabling_a_cinema_with_future_showtimes_requires_resolving_them_first(): void
    {
        $this->admin();
        $cinema = $this->cinema();
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        $movie = Movie::create(['title' => 'Phim thử', 'duration' => 90, 'status' => 'now_showing']);
        Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $this->put(route('admin.cinemas.update', $cinema), [
            'name' => $cinema->name, 'status' => 'inactive',
        ])->assertSessionHasErrors('status');
        $this->put(route('admin.rooms.update', $room), [
            'cinema_id' => $cinema->id, 'name' => $room->name, 'type' => $room->type,
            'status' => 'inactive',
        ])->assertSessionHasErrors('status');
        $this->put(route('admin.cinemas.rooms.update', [$cinema, $room]), [
            'name' => $room->name, 'type' => $room->type, 'status' => 'inactive',
        ])->assertSessionHasErrors('status');
        $this->delete(route('admin.cinemas.rooms.destroy', [$cinema, $room]))
            ->assertSessionHasErrors('status');
    }

    public function test_price_rules_cannot_create_a_ticket_above_storage_limit(): void
    {
        $this->admin();
        $this->post(route('admin.ticket-pricing.store'), [
            'name' => 'Giá quá lớn', 'effect' => 'fixed_price',
            'amount' => '100000000', 'priority' => 1, 'active' => 1,
        ])->assertSessionHasErrors('amount');
    }

    public function test_monthly_movie_requires_at_least_one_review(): void
    {
        $this->admin();
        $this->put(route('admin.monthly-movies.settings'), [
            'min_rating' => 4, 'min_reviews' => 0,
        ])->assertSessionHasErrors('min_reviews');
        $movie = Movie::create(['title' => 'Phim đang chiếu', 'duration' => 90,
            'status' => 'now_showing']);
        $this->patch(route('admin.monthly-movies.update', $movie), [
            'rating_avg' => 4.5, 'review_count' => 0, 'is_monthly_featured' => 1,
        ])->assertSessionHasErrors('rating_avg');
    }

    public function test_quick_room_create_rejects_duplicate_name_and_manual_seat_rejects_bad_row(): void
    {
        $this->admin();
        $cinema = $this->cinema();
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        $this->post(route('admin.cinemas.rooms.store', $cinema), [
            'name' => 'Phòng A', 'type' => '2D', 'status' => 'active',
        ])->assertSessionHasErrors('name');
        $this->post(route('admin.seats.store'), [
            'cinema_id' => $cinema->id, 'room_id' => $room->id,
            'seat_row' => '@', 'seat_number' => 1, 'seat_type' => 'normal',
            'extra_price' => 0, 'status' => 1,
        ])->assertSessionHasErrors('seat_row');
    }

    public function test_quoted_ticket_price_must_fit_ticket_column_after_surcharges(): void
    {
        $cinema = $this->cinema();
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A',
            'type' => '2D', 'status' => 'active']);
        $movie = Movie::create(['title' => 'Phim thử', 'duration' => 90,
            'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => '99999999.99', 'status' => 'active']);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A',
            'seat_number' => 1, 'seat_type' => 'normal', 'extra_price' => '999999.99']);
        $this->expectException(ValidationException::class);
        app(TicketPricingService::class)->quote($showtime, $seat);
    }
}
