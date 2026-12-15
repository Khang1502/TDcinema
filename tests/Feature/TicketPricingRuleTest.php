<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Room, Seat, Showtime, TicketPriceRule, User};
use App\Services\TicketPricingService;
use App\Services\BookingService;
use Database\Seeders\TicketPricingDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketPricingRuleTest extends TestCase
{
    use RefreshDatabase;

    private function showAndSeat(): array
    {
        $cinema = Cinema::create(['name' => 'Rạp bảng giá', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => 'IMAX', 'total_seats' => 1]);
        $movie = Movie::create(['title' => 'Phim bảng giá', 'duration' => 100, 'status' => 'now_showing', 'is_imax' => true]);
        $show = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDays(2)->setTime(19, 30),
            'end_time' => now()->addDays(2)->setTime(21, 10),
            'base_price' => '80000.50', 'status' => 'active',
        ]);
        $seat = Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => 1,
            'seat_type' => 'vip', 'extra_price' => '10000.25', 'status' => 1]);

        return [$show, $seat, $cinema];
    }

    public function test_no_rule_preserves_showtime_and_seat_price_in_cents(): void
    {
        [$show, $seat] = $this->showAndSeat();

        $quote = app(TicketPricingService::class)->quote($show, $seat);

        $this->assertSame(8000050, $quote['base_price']);
        $this->assertSame(1000025, $quote['seat_surcharge']);
        $this->assertSame(9000075, $quote['final_price']);
        $this->assertSame([], $quote['rule_ids']);
    }

    public function test_scope_priority_and_stacking_have_stable_results(): void
    {
        [$show, $seat, $cinema] = $this->showAndSeat();
        TicketPriceRule::create(['name' => 'Sai rạp', 'priority' => 100, 'effect' => 'fixed_price',
            'amount' => '1.00', 'conditions' => ['cinema_id' => $cinema->id + 100], 'active' => true]);
        $primary = TicketPriceRule::create(['name' => 'Giá IMAX', 'priority' => 20, 'effect' => 'fixed_price',
            'amount' => '95000.00', 'conditions' => ['cinema_id' => $cinema->id, 'room_id' => $show->room_id,
                'format' => 'IMAX', 'seat_type' => 'vip'], 'active' => true]);
        TicketPriceRule::create(['name' => 'Cùng ưu tiên nhưng sau', 'priority' => 20, 'effect' => 'fixed_price',
            'amount' => '1.00', 'conditions' => [], 'active' => true]);
        $surcharge = TicketPriceRule::create(['name' => 'Phụ thu cộng dồn', 'priority' => 10, 'effect' => 'surcharge',
            'amount' => '5000.50', 'conditions' => [], 'stackable' => true, 'active' => true]);
        TicketPriceRule::create(['name' => 'Không cộng dồn', 'priority' => 5, 'effect' => 'discount',
            'amount' => '9000.00', 'conditions' => [], 'active' => true]);

        $quote = app(TicketPricingService::class)->quote($show, $seat);

        $this->assertSame(9500000, $quote['base_price']);
        $this->assertSame(500050, $quote['rule_adjustment']);
        $this->assertSame(11000075, $quote['final_price']);
        $this->assertSame([$primary->id, $surcharge->id], $quote['rule_ids']);
    }

    public function test_time_window_and_verified_audience_are_enforced(): void
    {
        [$show, $seat] = $this->showAndSeat();
        $start = $show->start_time;
        $rule = TicketPriceRule::create(['name' => 'Giá sinh viên buổi tối', 'priority' => 5,
            'effect' => 'discount', 'amount' => '20000.00', 'active' => true,
            'starts_at' => $start->copy()->subDay(), 'ends_at' => $start->copy()->addDay(),
            'conditions' => ['audience' => 'student', 'time_from' => '19:00', 'time_to' => '21:00',
                'weekdays' => [$start->dayOfWeekIso], 'holiday_dates' => [$start->toDateString()]]]);
        $customer = User::factory()->create(['role' => 'customer']);

        $this->assertSame(9000075, app(TicketPricingService::class)->quote($show, $seat, $customer)['final_price']);
        $quote = app(TicketPricingService::class)->quote($show, $seat, $customer, 'student');
        $this->assertSame(7000075, $quote['final_price']);
        $this->assertSame([$rule->id], $quote['rule_ids']);
        $rule->update(['ends_at' => $start->copy()->subMinute()]);
        $this->assertSame(9000075, app(TicketPricingService::class)->quote($show, $seat, $customer, 'student')['final_price']);
    }

    public function test_online_booking_total_uses_the_same_active_rule_as_the_quote(): void
    {
        [$show, $seat, $cinema] = $this->showAndSeat();
        TicketPriceRule::create(['name' => 'Giá rạp', 'priority' => 5, 'effect' => 'fixed_price',
            'amount' => '50000.00', 'conditions' => ['cinema_id' => $cinema->id], 'active' => true]);

        $this->assertSame(60000.0, app(BookingService::class)->calculateTicketTotal($show, collect(['A1'])));
    }

    public function test_advance_sale_rule_only_applies_when_showtime_is_far_enough_away(): void
    {
        [$show, $seat] = $this->showAndSeat();
        $rule = TicketPriceRule::create(['name' => 'Mở bán sớm', 'priority' => 5,
            'effect' => 'discount', 'amount' => '10000.00', 'active' => true,
            'conditions' => ['min_advance_days' => 7]]);

        $this->assertSame([], app(TicketPricingService::class)->quote($show, $seat)['rule_ids']);
        $show->update(['start_time' => now()->addDays(8)->setTime(19, 30),
            'end_time' => now()->addDays(8)->setTime(21, 10)]);
        $quote = app(TicketPricingService::class)->quote($show->fresh(), $seat);
        $this->assertSame([$rule->id], $quote['rule_ids']);
        $this->assertSame(8000075, $quote['final_price']);
    }

    public function test_unknown_condition_never_turns_a_rule_into_a_global_discount(): void
    {
        [$show, $seat] = $this->showAndSeat();
        TicketPriceRule::create(['name' => 'Sai điều kiện', 'priority' => 5,
            'effect' => 'discount', 'amount' => '10000.00', 'active' => true,
            'conditions' => ['mistyped_cinema_id' => 999]]);

        $this->assertSame([], app(TicketPricingService::class)->quote($show, $seat)['rule_ids']);
    }

    public function test_rollback_refuses_to_delete_existing_price_rules(): void
    {
        TicketPriceRule::create(['name' => 'Giá cần giữ', 'priority' => 1,
            'effect' => 'fixed_price', 'amount' => '50000', 'conditions' => [], 'active' => true]);
        $migration = require database_path('migrations/2026_12_05_000005_create_ticket_price_rules.php');

        try {
            $migration->down();
            $this->fail('Rollback phải từ chối xóa quy tắc giá đã cấu hình.');
        } catch (\RuntimeException $exception) {
            $this->assertTrue(Schema::hasTable('ticket_price_rules'));
            $this->assertDatabaseCount('ticket_price_rules', 1);
        }
    }

    public function test_default_holiday_surcharge_takes_precedence_over_weekend(): void
    {
        [$show, $seat] = $this->showAndSeat();
        $this->seed(TicketPricingDefaultsSeeder::class);
        $this->seed(TicketPricingDefaultsSeeder::class);
        $this->assertDatabaseCount('ticket_price_rules', 2);

        foreach ([
            '2027-04-29' => 0,
            '2027-04-30' => 4000000,
            '2027-05-01' => 4000000,
            '2027-05-08' => 3000000,
            '2027-02-06' => 4000000,
            '2027-04-16' => 4000000,
            '2027-07-27' => 4000000,
            '2027-11-24' => 4000000,
        ] as $day => $adjustment) {
            $show->update(['start_time' => $day.' 19:30:00', 'end_time' => $day.' 21:10:00']);
            $quote = app(TicketPricingService::class)->quote($show->fresh(), $seat);
            $this->assertSame($adjustment, $quote['rule_adjustment'], $day);
        }

        $holiday = TicketPriceRule::where('name', 'Phụ thu ngày lễ Việt Nam')->firstOrFail();
        $holiday->update(['name' => 'Giá lễ do quản trị đặt', 'amount' => '45000.00']);
        $this->seed(TicketPricingDefaultsSeeder::class);
        $this->assertDatabaseCount('ticket_price_rules', 2);
        $this->assertSame('45000.00', $holiday->fresh()->amount);
    }
}
