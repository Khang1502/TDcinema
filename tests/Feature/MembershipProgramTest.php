<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Invoice, MembershipLevel, MembershipSetting, MembershipTransaction, Movie, Order, Payment, PaymentAllocation, Promotion, RefundRequest, Room, Seat, Showtime, Ticket, User};
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MembershipProgramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void { parent::setUp(); Cache::flush(); }
    private function customer(int $points = 0): User { return User::factory()->create(['role'=>'customer','points'=>$points,'email_verified_at'=>now()]); }
    private function levelData(array $changes = []): array
    {
        return array_replace(['name'=>'Thành viên kim cương','min_points'=>5000,'discount_percent'=>15,'description'=>'Đặc quyền điện ảnh',
            'benefits_text'=>"Quà sinh nhật tại rạp\nƯu tiên hỗ trợ",'color'=>'violet','is_active'=>1], $changes);
    }
    private function booking(User $user): Showtime
    {
        $cinema = Cinema::create(['name'=>'TD Test','address'=>'01 Điện Ảnh','city'=>'TP.HCM']);
        $room = Room::create(['cinema_id'=>$cinema->id,'name'=>'Phòng 1','type'=>'2D','total_seats'=>2]);
        foreach ([1,2] as $number) Seat::create(['room_id'=>$room->id,'seat_row'=>'A','seat_number'=>$number,'seat_type'=>'normal','status'=>1]);
        $movie = Movie::create(['title'=>'Phim thành viên','duration'=>90,'status'=>'now_showing']);
        $showtime = Showtime::create(['movie_id'=>$movie->id,'room_id'=>$room->id,'start_time'=>now()->addDay(),'end_time'=>now()->addDay()->addHours(2),'base_price'=>60000,'status'=>'active']);
        $this->actingAs($user)->postJson(route('booking.hold',$showtime),['seats'=>['A1','A2']])->assertOk();
        $combo = FoodItem::create(['name' => 'Combo thành viên', 'price' => 20000, 'status' => 'available']);
        $this->get(route('booking.payment',['showtime'=>$showtime,'items'=>[$combo->id=>1]]))->assertOk();
        return $showtime;
    }

    public function test_guests_can_read_tiers_and_benefits_without_having_to_log_in(): void
    {
        $this->get(route('membership.index'))->assertOk()->assertSee('Cấp bậc & quyền lợi',false)->assertSee('Thành viên bạc')->assertSee('Chính sách thành viên')->assertSee('Tham gia ngay');
        $this->get(route('customer.membership'))->assertRedirect(route('login'));
    }
    public function test_points_determine_tier_and_progress_across_header_profile_and_policy(): void
    {
        $user = $this->customer(1250);
        $user->forceFill(['membership_level_id'=>MembershipLevel::where('min_points',0)->value('id')])->save();
        $summary = app(MembershipService::class)->summary($user);
        $this->assertSame('Thành viên bạc',$summary['level']->name);
        $this->assertSame(1750,$summary['remaining']);
        $this->assertEquals(12.5,$summary['progress']);
        foreach (['customer.membership','customer.policy','profile.edit','customer.tickets'] as $route) {
            $this->actingAs($user)->get(route($route))->assertOk()->assertSee('Thành viên bạc')->assertSee('1.250')->assertDontSee('Tổng chi tiêu 2025')->assertDontSee('@else');
        }
        $this->get(route('home'))->assertSee('Thành viên bạc');
    }
    public function test_tier_score_stays_independent_from_spendable_stars(): void
    {
        $user = $this->customer(100);
        $user->forceFill(['tier_points' => 3000])->save();
        $membership = app(MembershipService::class);

        $summary = $membership->summary($user->fresh());
        $this->assertSame(100, $summary['points']);
        $this->assertSame(3000, $summary['tier_points']);
        $this->assertSame('Thành viên vàng', $summary['level']->name);
        $this->assertSame('Thành viên vàng', $user->fresh()->member_tier->name);
        $this->assertSame(10000, $membership->discount($user->fresh(), 100000));

        $this->actingAs($user->fresh())->get(route('customer.membership'))->assertOk()
            ->assertSeeText('100 Stars khả dụng')
            ->assertSeeText('3.000 điểm xét hạng');
        $gift = Promotion::create(['name' => 'Quà hạng vàng', 'code' => 'TIER-GIFT',
            'type' => 'fixed', 'value' => 10000, 'start_date' => today(),
            'end_date' => today()->addDay(), 'status' => 'active',
            'is_member_gift' => true, 'min_member_points' => 3000]);
        $this->assertTrue(Promotion::eligibleFor($user->fresh())->whereKey($gift)->exists());
        $user->forceFill(['points' => 0])->save();
        $this->assertSame('Thành viên vàng', $user->fresh()->member_tier->name);
        $this->assertTrue(Promotion::eligibleFor($user->fresh())->whereKey($gift)->exists());
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.membership.members', [
            'level' => MembershipLevel::where('min_points', 3000)->value('id'),
        ]))->assertOk()->assertSee($user->email);
        $memberInDebt = $this->customer(0);
        $memberInDebt->forceFill(['tier_points' => -60])->save();
        $this->get(route('admin.membership.members', [
            'level' => MembershipLevel::where('min_points', 0)->value('id'),
        ]))->assertOk()->assertSee($memberInDebt->email);
    }

    public function test_membership_page_counts_paid_booking_occasions_without_double_counting_seats_or_food(): void
    {
        $member = $this->customer();
        $other = $this->customer();
        $manager = User::factory()->create(['role' => 'manager']);
        $cinema = Cinema::create(['name' => 'Rạp đếm lượt mua', 'address' => '1 Test', 'city' => 'HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'R1', 'type' => '2D']);
        $movie = Movie::create(['title' => 'Phim đếm lượt mua', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 80000, 'status' => 'active']);
        $seats = collect(range(1, 8))->mapWithKeys(fn (int $number) => [$number =>
            Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $number])]);
        $makeOrder = fn (User $buyer, int $amount) => Order::create([
            'user_id' => $buyer->id, 'cinema_id' => $cinema->id,
            'source' => 'online', 'status' => 'paid', 'total_amount' => $amount]);
        $makeTicket = fn (int $number, User $buyer, ?Order $order = null) => Ticket::create([
            'order_id' => $order?->id, 'user_id' => $buyer->id,
            'showtime_id' => $showtime->id, 'seat_id' => $seats[$number]->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now()]);
        $paid = fn (Ticket $ticket, ?Order $order = null, string $status = 'paid') => Payment::create([
            'order_id' => $order?->id, 'ticket_id' => $ticket->id,
            'amount' => 80000, 'method' => 'bank_transfer', 'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null]);

        $twoSeats = $makeOrder($member, 160000);
        $paid($makeTicket(1, $member, $twoSeats), $twoSeats);
        $paid($makeTicket(2, $member, $twoSeats), $twoSeats);
        $refundedOrder = $makeOrder($member, 80000);
        $refundedTicket = $makeTicket(3, $member, $refundedOrder);
        $refundedPayment = $paid($refundedTicket, $refundedOrder);
        $refundedTicket->update(['status' => 'cancelled']);
        RefundRequest::create(['order_id' => $refundedOrder->id,
            'ticket_id' => $refundedTicket->id, 'payment_id' => $refundedPayment->id,
            'cinema_id' => $cinema->id, 'requested_by' => $manager->id,
            'amount' => 80000, 'status' => 'approved', 'reason' => 'Đã hoàn vé']);
        $paid($makeTicket(4, $member));
        Payment::create(['ticket_id' => $makeTicket(8, $member)->id,
            'amount' => 80000, 'method' => 'bank_transfer',
            'status' => 'refunded', 'paid_at' => now()]);
        $failedOrder = $makeOrder($member, 80000);
        $paid($makeTicket(5, $member, $failedOrder), $failedOrder, 'failed');
        $foodOnly = $makeOrder($member, 20000);
        $food = FoodOrder::create(['order_id' => $foodOnly->id, 'total_price' => 20000,
            'status' => 'completed']);
        Payment::create(['order_id' => $foodOnly->id, 'food_order_id' => $food->id,
            'amount' => 20000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        $paid($makeTicket(6, $other, $makeOrder($other, 80000)));

        $allocatedOrder = $makeOrder($member, 100000);
        $allocatedTicket = $makeTicket(7, $member, $allocatedOrder);
        $allocatedFood = FoodOrder::create(['order_id' => $allocatedOrder->id,
            'total_price' => 20000, 'status' => 'completed']);
        $capture = Payment::create(['order_id' => $allocatedOrder->id,
            'food_order_id' => $allocatedFood->id, 'amount' => 100000,
            'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);
        foreach ([['ticket_id' => $allocatedTicket->id, 'amount' => 80000],
            ['food_order_id' => $allocatedFood->id, 'amount' => 20000]] as $share) {
            PaymentAllocation::create($share + ['payment_id' => $capture->id,
                'allocated_by' => $manager->id, 'evidence_reference' => 'QA-MEMBER-COUNT',
                'evidence_note' => 'Phân bổ khoản thu kiểm thử', 'allocated_at' => now()]);
        }

        $this->assertSame(5, app(MembershipService::class)->pageData($member)['paidBookingCount']);
        $this->actingAs($member)->get(route('customer.membership'))
            ->assertOk()->assertViewHas('paidBookingCount', 5)
            ->assertSeeText('Lượt mua vé đã thanh toán');
        auth()->logout();
        $this->get(route('membership.index'))->assertOk()
            ->assertDontSeeText('Lượt mua vé đã thanh toán')
            ->assertDontSeeText('Tổng chi tiêu hợp lệ');
    }
    public function test_membership_page_preserves_fractional_vnd_in_eligible_spend(): void
    {
        $member = $this->customer();
        $member->forceFill(['total_spent' => '120000.25'])->save();

        $this->actingAs($member)->get(route('customer.membership'))
            ->assertOk()->assertSeeText('Tổng chi tiêu hợp lệ')
            ->assertSeeText('120.000,25 đ');
    }
    public function test_award_adds_spendable_stars_and_tier_score_once_with_a_snapshot(): void
    {
        $user = $this->customer(100);
        $user->forceFill(['tier_points' => 3000])->save();
        $showtime = $this->booking($user);
        $ticket = Ticket::create(['user_id' => $user->id, 'showtime_id' => $showtime->id,
            'seat_id' => Seat::where('room_id', $showtime->room_id)->value('id'),
            'price' => 1500, 'status' => 'confirmed', 'booked_at' => now()]);
        $invoice = Invoice::create(['user_id' => $user->id, 'ticket_id' => $ticket->id,
            'total_amount' => 1500,
            'invoice_code' => 'TIER-EARN-1']);

        $this->assertSame(1, app(MembershipService::class)->award($invoice));
        $this->assertSame(101, $user->fresh()->points);
        $this->assertSame(3001, $user->fresh()->tier_points);
        $this->assertSame(1, $invoice->fresh()->tier_points_earned);
        $this->assertSame(0, app(MembershipService::class)->award($invoice));
        $this->assertSame(3001, $user->fresh()->tier_points);
        $this->assertDatabaseCount('membership_transactions', 1);
    }
    public function test_tier_migration_refuses_rollback_when_balances_differ(): void
    {
        $user = $this->customer(100);
        $user->forceFill(['tier_points' => 3000])->save();
        $migration = require database_path('migrations/2026_12_05_000001_separate_membership_tier_points.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
    public function test_management_requires_its_own_permission_and_basic_staff_cannot_adjust_points(): void
    {
        $member = $this->customer();
        $this->actingAs($member)->get(route('admin.membership.index'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'staff']))->post(route('admin.membership.points',$member),['points'=>100,'reason'=>'Test'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'manager']))->get(route('admin.membership.index'))->assertOk();
        $this->actingAs(User::factory()->create(['role'=>'manager','admin_permissions'=>['dashboard.view']]))->get(route('admin.membership.index'))->assertForbidden();
        $this->assertSame(0,$member->fresh()->points);
    }
    public function test_admin_can_manage_tiers_and_benefits_and_changes_are_visible_publicly(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $this->post(route('admin.membership.levels.store'),$this->levelData())->assertRedirect(route('admin.membership.index'));
        $level = MembershipLevel::where('min_points',5000)->firstOrFail();
        $this->assertSame(['Quà sinh nhật tại rạp','Ưu tiên hỗ trợ'],$level->benefits);
        $this->get(route('membership.index'))->assertSee('Thành viên kim cương')->assertSee('Quà sinh nhật tại rạp');
        $this->put(route('admin.membership.levels.update',$level),$this->levelData(['name'=>'Kim cương mới','benefits_text'=>'Quyền lợi mới']))->assertRedirect();
        $this->get(route('membership.index'))->assertSee('Kim cương mới')->assertSee('Quyền lợi mới')->assertDontSee('Quà sinh nhật tại rạp');
        $this->put(route('admin.membership.levels.update',$level),$this->levelData(['is_active'=>0]))->assertRedirect();
        $this->get(route('membership.index'))->assertDontSee('Thành viên kim cương');
        $this->delete(route('admin.membership.levels.destroy',$level))->assertRedirect();
        $this->assertDatabaseMissing('membership_levels',['id'=>$level->id]);
    }
    public function test_invalid_tiers_cannot_break_the_base_tier_or_publish_unsafe_colors(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach ([['min_points'=>1000],['discount_percent'=>101],['color'=>'url(javascript:bad)'],['benefits_text'=>str_repeat('a',161)]] as $change) {
            $this->post(route('admin.membership.levels.store'),$this->levelData($change))->assertSessionHasErrors();
        }
        $base = MembershipLevel::where('min_points',0)->firstOrFail();
        $this->put(route('admin.membership.levels.update',$base),$this->levelData(['min_points'=>0,'is_active'=>0]))->assertSessionHasErrors('min_points');
        $this->delete(route('admin.membership.levels.destroy',$base))->assertSessionHas('error');
        $this->assertTrue($base->fresh()->is_active);
    }
    public function test_admin_can_set_page_content_and_point_rate(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']))->put(route('admin.membership.settings.update'),['name'=>'TD Club','title'=>'Trải nghiệm mới','subtitle'=>'Nội dung từ admin','earn_unit'=>2000,'is_enabled'=>1,'terms'=>'Chính sách mới'])->assertRedirect();
        $this->get(route('membership.index'))->assertSee('TD Club')->assertSee('Trải nghiệm mới')->assertSee('Nội dung từ admin')->assertSee('Chính sách mới')->assertSee('2.000 đ');
        $this->assertEquals(2000,MembershipSetting::current()->earn_unit);
    }
    public function test_admin_point_adjustments_are_audited_and_automatically_change_tier(): void
    {
        $member = $this->customer(950);
        $admin = User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin)->post(route('admin.membership.points',$member),['points'=>100,'reason'=>'Bổ sung điểm'])->assertRedirect();
        $this->assertSame(1050,$member->fresh()->points);
        $this->assertDatabaseHas('membership_transactions',['user_id'=>$member->id,'actor_id'=>$admin->id,'points'=>100,'balance_after'=>1050,'description'=>'Bổ sung điểm']);
        $this->assertSame('Thành viên bạc',$member->fresh()->member_tier->name);
        $this->post(route('admin.membership.points',$member),['points'=>-2000,'reason'=>'Không hợp lệ'])->assertSessionHasErrors('points');
        $this->post(route('admin.membership.points',$member),['points'=>100])->assertSessionHasErrors('reason');
        $this->assertSame(1050,$member->fresh()->points);
        $this->actingAs($member->fresh())->get(route('customer.membership'))->assertSee('Bổ sung điểm')->assertSee('+100');
    }
    public function test_member_search_and_tier_filters_use_current_points_and_hide_staff(): void
    {
        $silver = $this->customer(1500);
        $gold = $this->customer(4000);
        $staff = User::factory()->create(['role'=>'staff','name'=>'Không phải hội viên']);
        $this->actingAs(User::factory()->create(['role'=>'admin']))->get(route('admin.membership.members',['level'=>MembershipLevel::where('min_points',1000)->value('id')]))->assertSee($silver->email)->assertDontSee($gold->email)->assertDontSee($staff->name);
        $this->get(route('admin.membership.members',['q'=>$gold->email]))->assertSee($gold->email)->assertDontSee($silver->email);
    }
    public function test_member_discount_is_used_in_invoice_and_points_are_awarded_once_on_paid_amount(): void
    {
        config(['services.momo.mode'=>'demo']);
        $user = $this->customer(1000);
        $showtime = $this->booking($user);
        $this->get(route('booking.payment',$showtime))->assertViewHas('memberDiscount',7000)->assertViewHas('promoDiscount',7000);
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'momo','total'=>1]);
        $this->assertSame(1000,$user->fresh()->points);
        $this->actingAs($user->fresh())->get(route('customer.membership'))
            ->assertOk()->assertViewHas('summary', fn ($summary) => $summary['eligible_spend_cents'] === 0);
        $url = $response->headers->get('Location');
        $this->get($url)->assertViewHas('success',true)->assertViewHas('grandTotal',133000)->assertViewHas('pointsEarned',133);
        $this->assertEquals(133000,Payment::sum('amount'));
        $invoice = Invoice::firstOrFail();
        $this->assertEquals(7000,$invoice->membership_discount);
        $this->assertSame('Thành viên bạc',$invoice->membership_level_name);
        $this->assertSame(1133,$user->fresh()->points);
        $this->actingAs($user->fresh())->get(route('customer.membership'))
            ->assertOk()->assertViewHas('summary', fn ($summary) => $summary['eligible_spend_cents'] === 13300000)
            ->assertSeeText('Tổng chi tiêu hợp lệ')->assertSeeText('133.000 đ');
        $this->assertSame(0,app(MembershipService::class)->award($invoice));
        $this->get($url)->assertViewHas('success', true);
        $this->assertDatabaseCount('membership_transactions',1);
        $this->assertSame(1133,$user->fresh()->points);
    }
    public function test_coupon_replaces_member_discount_and_removing_it_restores_the_tier_discount(): void
    {
        $user = $this->customer(3000);
        $showtime = $this->booking($user);
        $promo = Promotion::create(['name'=>'Ưu đãi','code'=>'MEMBERTEST','type'=>'fixed','value'=>25000,'start_date'=>today(),'end_date'=>today()->addDay(),'status'=>'active','usage_limit'=>2]);
        $this->postJson(route('booking.promo.apply'),['code'=>$promo->code,'showtime_id'=>$showtime->id])->assertJsonPath('discount',25000);
        $this->get(route('booking.payment',$showtime))->assertViewHas('promoDiscount',25000);
        $this->deleteJson(route('booking.promo.remove',['showtime_id'=>$showtime->id]))->assertJsonPath('discount',14000);
        $this->get(route('booking.payment',$showtime))->assertViewHas('promoDiscount',14000);
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'onepay','promo_code'=>$promo->code]);
        $this->get($response->headers->get('Location'))->assertViewHas('grandTotal',115000);
        $this->assertEquals(0,Invoice::first()->membership_discount);
        $this->assertSame(3115,$user->fresh()->points);
        $this->assertEquals(1,$promo->fresh()->usage_limit);
    }
    public function test_failed_payment_never_awards_points_and_disabling_program_keeps_existing_balance(): void
    {
        $user = $this->customer(1000);
        $showtime = $this->booking($user);
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'onepay']);
        $this->get(str_replace('resultCode=0','resultCode=1',$response->headers->get('Location')))->assertForbidden();
        $this->assertSame(1000,$user->fresh()->points);
        $this->assertDatabaseCount('membership_transactions',0);
        MembershipSetting::current()->update(['is_enabled'=>false]);
        app(MembershipService::class)->refresh();
        $this->get(route('booking.payment',$showtime))->assertViewHas('memberDiscount',0);
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'onepay']);
        $this->get($response->headers->get('Location'))->assertViewHas('grandTotal',140000)->assertViewHas('pointsEarned',0);
        $this->assertSame(1000,$user->fresh()->points);
        $this->assertDatabaseCount('membership_transactions',0);
    }
    public function test_point_award_failure_rolls_back_tickets_invoice_and_promotion_use(): void
    {
        $user = $this->customer(950);
        $showtime = $this->booking($user);
        $this->partialMock(MembershipService::class,fn ($mock) => $mock->shouldReceive('award')->once()->andThrow(\Illuminate\Validation\ValidationException::withMessages(['points'=>'Điểm chưa thể cộng.'])));
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'onepay']);
        $this->get($response->headers->get('Location'))->assertViewHas('success',false);
        $this->assertDatabaseCount('invoices',0);
        $this->assertDatabaseCount('tickets',0);
        $this->assertSame(950,$user->fresh()->points);
    }

    public function test_failure_after_point_award_rolls_back_points_ledger_and_all_booking_records(): void
    {
        $user = $this->customer(950);
        $showtime = $this->booking($user);
        $promo = Promotion::create(['name'=>'Ưu đãi','code'=>'ROLLBACKSTARS','type'=>'fixed','value'=>20000,'start_date'=>today(),'end_date'=>today()->addDay(),'status'=>'active','usage_limit'=>2]);
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: App\\Models\\FoodOrder', function () use ($user) {
            $this->assertSame(1070, $user->fresh()->points);
            $this->assertDatabaseCount('membership_transactions', 1);
            throw \Illuminate\Validation\ValidationException::withMessages(['combo'=>'Không thể hoàn tất đơn combo.']);
        });
        $response = $this->post(route('booking.payment.process',$showtime),['payment_method'=>'onepay','promo_code'=>$promo->code]);
        $this->get($response->headers->get('Location'))->assertViewHas('success',false)->assertViewHas('pointsEarned',0);
        foreach (['tickets','payments','invoices','food_orders','membership_transactions'] as $table) $this->assertDatabaseCount($table,0);
        $this->assertSame(950,$user->fresh()->points);
        $this->assertEquals(0,$user->fresh()->total_spent);
        $this->assertSame(2,$promo->fresh()->usage_limit);
    }
}
