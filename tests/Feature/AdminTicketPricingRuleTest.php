<?php

namespace Tests\Feature;

use App\Models\{Cinema, Movie, Room, Showtime, TicketPriceRule, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTicketPricingRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_disable_a_scoped_price_rule(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cinema = Cinema::create(['name' => 'Rạp giá', 'address' => 'A', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Rạp 1', 'type' => '2D', 'total_seats' => 10]);

        $this->actingAs($admin)->get(route('admin.ticket-pricing.index'))->assertOk()->assertSee('Bảng giá vé');
        $this->post(route('admin.ticket-pricing.store'), [
            'name' => 'Giá tối cuối tuần', 'effect' => 'surcharge', 'amount' => '10000.50',
            'priority' => 10, 'stackable' => '1', 'active' => '1',
            'conditions' => ['cinema_id' => $cinema->id, 'room_id' => $room->id,
                'weekend' => '1', 'time_from' => '18:00', 'time_to' => '23:00'],
        ])->assertRedirect(route('admin.ticket-pricing.index'));

        $rule = TicketPriceRule::sole();
        $this->assertSame('10000.50', $rule->amount);
        $this->assertSame($cinema->id, $rule->conditions['cinema_id']);
        $this->patch(route('admin.ticket-pricing.toggle', $rule), ['active' => '0'])
            ->assertRedirect(route('admin.ticket-pricing.index'));
        $this->assertFalse($rule->fresh()->active);
    }

    public function test_manager_cannot_create_global_or_other_cinema_price_rule(): void
    {
        $own = Cinema::create(['name' => 'Rạp của tôi', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $own->id]);

        $this->actingAs($manager)->post(route('admin.ticket-pricing.store'), [
            'name' => 'Toàn hệ thống', 'effect' => 'fixed_price', 'amount' => '50000',
        ])->assertForbidden();
        $this->post(route('admin.ticket-pricing.store'), [
            'name' => 'Rạp khác', 'effect' => 'fixed_price', 'amount' => '50000',
            'conditions' => ['cinema_id' => $other->id],
        ])->assertForbidden();
        $this->assertDatabaseCount('ticket_price_rules', 0);
    }

    public function test_manager_can_manage_only_rules_of_their_assigned_cinema(): void
    {
        $own = Cinema::create(['name' => 'Rạp của tôi', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $own->id]);
        TicketPriceRule::create(['name' => 'Giá rạp khác', 'effect' => 'fixed_price',
            'amount' => '50000', 'conditions' => ['cinema_id' => $other->id]]);

        $this->actingAs($manager)->post(route('admin.ticket-pricing.store'), [
            'name' => 'Giá rạp mình', 'effect' => 'fixed_price', 'amount' => '60000',
            'conditions' => ['cinema_id' => $own->id],
        ])->assertRedirect(route('admin.ticket-pricing.index'));
        $this->get(route('admin.ticket-pricing.index'))->assertOk()->assertSee('Giá rạp mình')->assertDontSee('Giá rạp khác');
        $this->get(route('admin.ticket-pricing.edit', TicketPriceRule::where('name', 'Giá rạp khác')->firstOrFail()))->assertForbidden();
    }

    public function test_empty_optional_holiday_date_from_form_does_not_block_saving(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.ticket-pricing.store'), [
            'name' => 'Giá cơ bản QA', 'effect' => 'fixed_price', 'amount' => '80000',
            'conditions' => ['holiday_dates' => ['']],
        ])->assertRedirect(route('admin.ticket-pricing.index'))->assertSessionHasNoErrors();
        $this->assertSame([], TicketPriceRule::sole()->conditions);
    }

    public function test_rule_rejects_room_from_other_cinema_and_invalid_time_window(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp A', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp B', 'address' => 'B', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $other->id, 'name' => 'Rạp 1', 'type' => '2D', 'total_seats' => 10]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.ticket-pricing.store'), [
            'name' => 'Sai phòng', 'effect' => 'fixed_price', 'amount' => '50000',
            'conditions' => ['cinema_id' => $cinema->id, 'room_id' => $room->id,
                'time_from' => '23:00', 'time_to' => '18:00'],
        ])->assertSessionHasErrors(['conditions.room_id']);
        $this->post(route('admin.ticket-pricing.store'), [
            'name' => 'Sai giờ', 'effect' => 'fixed_price', 'amount' => '50000',
            'conditions' => ['cinema_id' => $cinema->id,
                'time_from' => '23:00', 'time_to' => '18:00'],
        ])->assertSessionHasErrors(['conditions.time_to']);
        $this->assertDatabaseCount('ticket_price_rules', 0);
    }

    public function test_admin_cannot_activate_an_audience_discount_without_verification_flow(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.ticket-pricing.store'), [
            'name' => 'Giá sinh viên', 'effect' => 'discount', 'amount' => '10000',
            'active' => '1', 'conditions' => ['audience' => 'student'],
        ])->assertSessionHasErrors('conditions.audience');
        $this->assertDatabaseCount('ticket_price_rules', 0);
    }

    public function test_admin_can_filter_rules_by_name_status_and_cinema(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cinema = Cinema::create(['name' => 'Rạp A', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp B', 'address' => 'B', 'city' => 'HCM']);
        TicketPriceRule::create(['name' => 'Giá cuối tuần A', 'effect' => 'surcharge', 'amount' => '10000',
            'conditions' => ['cinema_id' => $cinema->id], 'active' => true]);
        TicketPriceRule::create(['name' => 'Giá cuối tuần B', 'effect' => 'surcharge', 'amount' => '10000',
            'conditions' => ['cinema_id' => $other->id], 'active' => true]);
        TicketPriceRule::create(['name' => 'Giá ngày thường A', 'effect' => 'discount', 'amount' => '5000',
            'conditions' => ['cinema_id' => $cinema->id], 'active' => false]);

        $this->actingAs($admin)->get(route('admin.ticket-pricing.index', [
            'q' => 'cuối tuần', 'status' => 'active', 'cinema_id' => $cinema->id,
        ]))->assertOk()->assertSee('Giá cuối tuần A')->assertDontSee('Giá cuối tuần B')
            ->assertDontSee('Giá ngày thường A')->assertSee('Tổng quy tắc');
    }

    public function test_list_opens_without_settings_form_and_create_page_contains_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.ticket-pricing.index'))
            ->assertOk()->assertSee('Danh sách bảng giá')->assertSee('Thêm quy tắc')
            ->assertDontSee('Lưu quy tắc');
        $this->get(route('admin.ticket-pricing.create'))
            ->assertOk()->assertSee('Quy tắc mới')->assertSee('Lưu quy tắc')
            ->assertSee('Ngày lễ Việt Nam');
    }

    public function test_rule_rejects_unsupported_format_and_mismatched_showtime_scope(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cinema = Cinema::create(['name' => 'Rạp A', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp B', 'address' => 'B', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng A', 'type' => '2D', 'total_seats' => 10]);
        $otherRoom = Room::create(['cinema_id' => $other->id, 'name' => 'Phòng B', 'type' => '2D', 'total_seats' => 10]);
        $movie = Movie::create(['title' => 'Phim thử bảng giá', 'duration' => 100, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $otherRoom->id,
            'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addMinutes(100),
            'base_price' => '80000', 'status' => 'active']);
        $url = route('admin.ticket-pricing.store');
        $base = ['name' => 'Sai phạm vi', 'effect' => 'fixed_price', 'amount' => '70000'];

        $this->actingAs($admin)->post($url, $base + ['conditions' => ['format' => '4DX']])
            ->assertSessionHasErrors('conditions.format');
        $this->post($url, $base + ['conditions' => ['room_id' => $room->id, 'format' => 'IMAX']])
            ->assertSessionHasErrors('conditions.format');
        $this->post($url, $base + ['conditions' => ['cinema_id' => $cinema->id, 'showtime_id' => $showtime->id]])
            ->assertSessionHasErrors('conditions.showtime_id');
        $this->post($url, $base + ['conditions' => ['room_id' => $room->id, 'showtime_id' => $showtime->id]])
            ->assertSessionHasErrors('conditions.showtime_id');
        $this->post($url, $base + ['conditions' => ['showtime_id' => $showtime->id, 'format' => 'IMAX']])
            ->assertSessionHasErrors('conditions.format');
        $this->assertDatabaseCount('ticket_price_rules', 0);
    }
}
