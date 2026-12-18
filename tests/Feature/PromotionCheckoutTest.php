<?php

namespace Tests\Feature;

use App\Models\{Cinema, FoodItem, FoodOrder, Invoice, Movie, Order, Payment, Promotion, Room, Seat, Showtime, Ticket, TicketPriceRule, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Facades\Storage;
use App\Services\RevenueReportService;
use Tests\TestCase;

class PromotionCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function promo(array $changes = []): Promotion
    {
        return Promotion::create(array_replace(['name' => 'Ưu đãi xem phim', 'code' => 'TD'.(Promotion::count() + 1), 'type' => 'percent', 'value' => 20,
            'start_date' => today(), 'end_date' => today()->addDays(30), 'status' => 'active', 'usage_limit' => 2], $changes));
    }

    private function booking(int $count = 1): Showtime
    {
        $cinema = Cinema::create(['name' => 'TD Cinema Test', 'address' => '01 Điện Ảnh', 'city' => 'TP.HCM']);
        $room = Room::create(['cinema_id' => $cinema->id, 'name' => 'Phòng 1', 'type' => '2D', 'total_seats' => $count]);
        for ($i = 1; $i <= $count; $i++) Seat::create(['room_id' => $room->id, 'seat_row' => 'A', 'seat_number' => $i, 'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1]);
        $movie = Movie::create(['title' => 'Phim ưu đãi', 'duration' => 90, 'status' => 'now_showing']);
        $showtime = Showtime::create(['movie_id' => $movie->id, 'room_id' => $room->id, 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 60000, 'status' => 'active']);
        $this->actingAs(User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]));
        $this->postJson(route('booking.hold', $showtime), ['seats' => array_map(fn ($i) => 'A'.$i, range(1, $count))])->assertOk();
        $combo = FoodItem::create(['name' => 'Combo thử mặc định', 'price' => 20000, 'status' => 'available']);
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))->assertOk();

        return $showtime;
    }

    public function test_return_query_cannot_claim_a_payment_without_a_server_issued_demo_signature(): void
    {
        $showtime = $this->booking();
        $this->withSession(['booking.pending_payment' => [
            'showtime_id' => $showtime->id,
            'method' => 'onepay',
            'mode' => 'demo',
            'combo_total' => 0,
            'combo_items' => [],
        ]]);

        $this->get(route('booking.payment.return', [
            'resultCode' => 0,
            'extraData' => http_build_query(['showtime_id' => $showtime->id, 'seats' => 'A1', 'combo_total' => 0]),
        ]))->assertForbidden();

        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_combo_total_in_a_url_cannot_create_a_charge_without_real_items(): void
    {
        $showtime = $this->booking();
        session()->forget(['booking.combo_total', 'booking.combo_items']);

        $this->get(route('booking.payment', ['showtime' => $showtime, 'combo_total' => 999999]))
            ->assertOk()->assertViewHas('comboTotal', 0.0);
        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', true)
            ->assertViewHas('grandTotal', 60000.0);
        $this->assertDatabaseCount('food_orders', 0);
    }

    public function test_demo_checkout_redeems_stars_and_shows_separate_discount_on_receipt(): void
    {
        $showtime = $this->booking();
        $customer = auth()->user();
        $customer->forceFill(['points' => 100, 'tier_points' => 0])->save();

        $this->get(route('booking.payment', $showtime))->assertOk()
            ->assertSee('id="redeemPoints"', false);
        $redirect = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'momo', 'redeem_points' => 10, 'quoted_amount' => 79000,
        ]);
        $redirect->assertRedirect();
        $this->get($redirect->headers->get('Location'))->assertOk()
            ->assertViewHas('success', true)
            ->assertSee('Đã đổi 10 Stars');

        $this->assertSame(10, (int) Invoice::firstOrFail()->points_redeemed);
        $this->assertSame('79000.00', Order::firstOrFail()->total_amount);
        $this->assertSame(169, (int) $customer->fresh()->points);
    }

    public function test_checkout_rejects_unavailable_stars_before_issuing_a_ticket(): void
    {
        $showtime = $this->booking();

        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'momo', 'redeem_points' => 10, 'quoted_amount' => 79000,
        ])->assertRedirect(route('booking.payment', $showtime))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_online_checkout_uses_active_price_rule_and_preserves_snapshot(): void
    {
        $showtime = $this->booking();
        session()->forget(['booking.combo_total', 'booking.combo_items']);
        $rule = TicketPriceRule::create(['name' => 'Giá online', 'priority' => 5,
            'effect' => 'fixed_price', 'amount' => '50000.00',
            'conditions' => ['cinema_id' => $showtime->room->cinema_id], 'active' => true]);

        $this->get(route('booking.combo', $showtime))->assertOk()->assertSee('data-ticket-total="50000"', false);
        $this->get(route('booking.payment', $showtime))->assertOk()->assertViewHas('ticketTotal', 50000.0);
        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', true);
        $ticket = Ticket::firstOrFail();
        $this->assertEquals(50000, $ticket->price);
        $this->assertSame([$rule->id], $ticket->pricing_snapshot['rule_ids']);
        $rule->update(['amount' => '60000.00']);
        $this->assertSame(5000000, $ticket->fresh()->pricing_snapshot['base_price']);
    }

    public function test_online_return_rejects_a_ticket_price_changed_after_confirmation(): void
    {
        $showtime = $this->booking();
        session()->forget(['booking.combo_total', 'booking.combo_items']);
        $rule = TicketPriceRule::create(['name' => 'Giá tạm', 'priority' => 5,
            'effect' => 'fixed_price', 'amount' => '50000.00',
            'conditions' => ['cinema_id' => $showtime->room->cinema_id], 'active' => true]);
        $this->get(route('booking.payment', $showtime))->assertViewHas('ticketTotal', 50000.0);
        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);

        $rule->update(['amount' => '60000.00']);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', false)
            ->assertSee('Giá vé hoặc ưu đãi đã thay đổi');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
    }
    public function test_online_rejects_a_stale_amount_sent_by_the_browser(): void
    {
        $showtime = $this->booking();
        session()->forget(['booking.combo_total', 'booking.combo_items']);
        $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'onepay', 'quoted_amount' => 50000,
        ])->assertRedirect(route('booking.payment', $showtime))
            ->assertSessionHas('error');
        $this->assertNull(session('booking.pending_payment'));
    }

    public function test_online_ticket_snapshots_allocate_the_actual_paid_discount_per_seat(): void
    {
        $showtime = $this->booking(2);
        session()->forget(['booking.combo_total', 'booking.combo_items']);
        $promo = $this->promo();
        $redirect = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'onepay', 'promo_code' => $promo->code,
        ]);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', true);
        $snapshots = Ticket::orderBy('id')->get()->pluck('pricing_snapshot');
        $this->assertCount(2, $snapshots);
        $this->assertSame(12000000, $snapshots->sum('final_price'));
        $this->assertSame(9600000, $snapshots->sum('paid_cents'));
        $this->assertSame(2400000, $snapshots->sum('discount_cents'));
    }

    public function test_online_combo_checkout_rolls_back_when_tracked_stock_is_empty(): void
    {
        $showtime = $this->booking();
        $sku = \App\Models\InventoryItem::create(['name' => 'Nước online', 'unit' => 'piece', 'active' => true]);
        $combo = FoodItem::create(['name' => 'Combo online có tồn', 'price' => 20000, 'status' => 'available']);
        $combo->forceFill(['cost_price' => '7000.75'])->save();
        \App\Models\FoodRecipeIngredient::create([
            'food_item_id' => $combo->id, 'inventory_item_id' => $sku->id, 'quantity_milli' => 1000,
        ]);
        $combo->forceFill(['inventory_recipe_verified_at' => now()])->save();
        $this->get(route('booking.combo', $showtime))->assertOk()
            ->assertSee('Sản phẩm này đã hết hàng tại rạp này.');
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))
            ->assertRedirect(route('booking.combo', $showtime))->assertSessionHas('error');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseMissing('inventory_movements', ['type' => 'sale']);

        app(\App\Services\InventoryService::class)->move(
            $showtime->room->cinema_id, $sku->id, 1000, 'receipt',
            'qa-online-stock-1', auth()->id(), 'Nhập nước');
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))->assertOk();
        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', true);
        $this->assertSame(0, \App\Models\CinemaStock::sole()->quantity_milli);
        $this->assertSame(1000, FoodOrder::sole()->items()->firstOrFail()->recipe_snapshot[0]['total_milli']);
        $this->assertSame('7000.75', FoodOrder::sole()->items()->firstOrFail()->unit_cost_price);
    }
    public function test_online_combo_price_is_rechecked_at_checkout_commit(): void
    {
        $showtime = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo đổi giá', 'price' => 39000, 'status' => 'available']);
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 1]]))
            ->assertOk()->assertViewHas('comboTotal', 39000.0);
        $combo->update(['price' => 45000]);

        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get($redirect->headers->get('Location'))->assertViewHas('success', false)
            ->assertSee('Giá vé hoặc ưu đãi đã thay đổi');
        $this->assertDatabaseCount('food_order_items', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_checkout_rejects_a_seat_sold_after_the_hold_without_creating_an_order(): void
    {
        $showtime = $this->booking();
        $seat = Seat::where('room_id', $showtime->room_id)->firstOrFail();
        Ticket::create([
            'user_id' => User::factory()->create()->id, 'showtime_id' => $showtime->id,
            'seat_id' => $seat->id, 'price' => 60000, 'status' => 'confirmed', 'booked_at' => now(),
        ]);

        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get($redirect->headers->get('Location'))->assertOk()->assertViewHas('success', false)
            ->assertDontSee('Xem E-Ticket')->assertDontSee('In vé')->assertDontSee('Mã vé')
            ->assertSee('Về trang chủ');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_past_showtime_cannot_open_seat_selection_or_create_a_new_hold(): void
    {
        $showtime = $this->booking();
        app(\App\Services\BookingHoldService::class)->release();
        $showtime->update([
            'start_time' => now()->subHours(2),
            'end_time' => now()->subMinutes(30),
        ]);

        $this->get(route('booking.checkout', $showtime))->assertNotFound();
        $this->postJson(route('booking.hold', $showtime), ['seats' => ['A1']])->assertNotFound();
        $this->assertNull(Cache::get("booking-hold:{$showtime->id}:A1"));
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_paid_order_can_be_recovered_after_receipt_session_is_lost(): void
    {
        $showtime = $this->booking();
        $redirect = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $pending = session('booking.pending_payment');
        $this->assertNotEmpty($pending['idempotency_key'] ?? null);
        $url = $redirect->headers->get('Location');
        $this->get($url)->assertViewHas('success', true);
        $ticketId = Ticket::firstOrFail()->id;
        $points = auth()->user()->fresh()->points;

        session()->forget('booking.last_receipt');
        $this->withSession(['booking.pending_payment' => $pending]);
        $this->get($url)->assertOk()->assertViewHas('success', true)
            ->assertViewHas('bookingCode', Order::firstOrFail()->receiptCode());
        $this->assertSame($ticketId, Ticket::firstOrFail()->id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertSame($points, auth()->user()->fresh()->points);
    }

    public function test_momo_is_always_simulated_even_when_old_gateway_configuration_exists(): void
    {
        config(['services.momo.mode' => 'gateway', 'services.momo.endpoint' => 'https://example.test/charge']);
        Http::preventStrayRequests();
        Http::fake();
        $showtime = $this->booking();

        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'momo']);

        $response->assertRedirect()->assertSessionHas('booking.pending_payment.mode', 'demo');
        Http::assertNothingSent();
        $this->get($response->headers->get('Location'))->assertViewHas('success', true);
        $this->assertDatabaseHas('payments', ['method' => 'momo', 'status' => 'paid']);
    }

    public function test_public_promotions_only_show_real_available_or_upcoming_codes(): void
    {
        $active = $this->promo();
        $upcoming = $this->promo(['start_date' => today()->addDays(2)]);
        $expired = $this->promo(['end_date' => today()->subDay()]);
        $empty = $this->promo(['usage_limit' => 0]);
        $disabled = $this->promo(['status' => 'expired']);
        $this->get(route('promotions.index'))->assertOk()->assertSee($active->code)->assertDontSee($upcoming->code)->assertDontSee($expired->code)->assertDontSee($empty->code)->assertDontSee($disabled->code);
        $this->get(route('promotions.index', ['filter' => 'upcoming']))->assertOk()->assertSee($upcoming->code)->assertDontSee($active->code);
        $this->post(route('promotions.select', $active))->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Hãy đăng nhập để áp dụng ưu đãi này.')
            ->assertSessionHas('promotion.preferred_code', $active->code)
            ->assertSessionHas('url.intended', route('movies.index'));
        $this->get(route('login'))->assertOk()->assertSee('Hãy đăng nhập để áp dụng ưu đãi này.');
        $customer = User::factory()->create(['role' => 'customer']);
        $this->post(route('login'), ['email' => $customer->email, 'password' => 'password'])
            ->assertRedirect(route('movies.index'))
            ->assertSessionHas('promotion.preferred_code', $active->code);
        $this->assertEquals(2, $active->fresh()->usage_limit);
        $this->post(route('promotions.select', $expired))->assertSessionHasErrors('promo_code');
    }

    public function test_guest_promotion_selection_keeps_page_open_for_login_modal_and_preserves_code(): void
    {
        $active = $this->promo();

        $this->get(route('promotions.index'))->assertOk()
            ->assertSee('data-promo-select-guest', false)
            ->assertSee('id="authOverlay"', false);

        $this->postJson(route('promotions.select', $active))->assertOk()
            ->assertJsonPath('requires_login', true)
            ->assertJsonPath('message', 'Hãy đăng nhập để áp dụng ưu đãi này.')
            ->assertSessionHas('promotion.preferred_code', $active->code)
            ->assertSessionHas('url.intended', route('movies.index'));

        $customer = User::factory()->create(['role' => 'customer']);
        $this->post(route('login'), ['email' => $customer->email, 'password' => 'password'])
            ->assertRedirect(route('movies.index'))
            ->assertSessionHas('promotion.preferred_code', $active->code);
    }

    public function test_payment_lists_every_available_code_ranked_by_actual_savings_and_keeps_selected_code(): void
    {
        for ($i = 0; $i < 12; $i++) $this->promo(['type' => 'fixed', 'value' => 1000 + $i]);
        $best = $this->promo(['type' => 'fixed', 'value' => 25000]);
        $expired = $this->promo(['end_date' => today()->subDay()]);
        $this->post(route('promotions.select', $best));
        $showtime = $this->booking();
        $this->get(route('booking.payment', $showtime))->assertOk()->assertViewHas('availablePromos', fn ($items) => $items->count() === 13 && $items->first()->id === $best->id)
            ->assertViewHas('appliedPromo', fn ($item) => $item->id === $best->id)->assertViewHas('promoDiscount', 25000)->assertDontSee('data-code="'.$expired->code.'"', false);
    }

    public function test_checkout_combines_general_promotions_with_only_eligible_member_vouchers(): void
    {
        $common = $this->promo(['code'=>'GENERAL']);
        $gift = $this->promo(['code'=>'MEMBER','is_member_gift'=>true,'min_member_points'=>100,'type'=>'fixed','value'=>10000]);
        $showtime = $this->booking();
        $this->get(route('booking.payment',$showtime))->assertOk()
            ->assertViewHas('availablePromos',fn ($items) => $items->contains('id',$common->id) && !$items->contains('id',$gift->id));
        $this->postJson(route('booking.promo.apply'),['code'=>$gift->code,'showtime_id'=>$showtime->id])->assertUnprocessable();
        $member = auth()->user();
        $member->forceFill(['points'=>100])->save();
        $this->actingAs($member->fresh())->get(route('booking.payment',$showtime))->assertOk()
            ->assertViewHas('availablePromos',fn ($items) => $items->contains('id',$common->id) && $items->contains('id',$gift->id));
        $this->postJson(route('booking.promo.apply'),['code'=>$gift->code,'showtime_id'=>$showtime->id])->assertOk()->assertJsonPath('discount',10000);
        $this->assertSame(100,(int)$member->fresh()->points);
    }

    public function test_preview_uses_server_totals_and_does_not_consume_usage_on_repeated_selection(): void
    {
        $promo = $this->promo(['value' => 35, 'usage_limit' => 1]);
        $showtime = $this->booking();
        for ($i = 0; $i < 3; $i++) $this->postJson(route('booking.promo.apply'), ['code' => ' '.strtolower($promo->code).' ', 'showtime_id' => $showtime->id, 'total' => 99999999])
            ->assertOk()->assertJsonPath('discount', 28000)->assertJsonPath('total', 52000)->assertSessionHas('booking.promo_code', $promo->code);
        $this->assertEquals(1, $promo->fresh()->usage_limit);
        $this->get(route('booking.payment', $showtime))->assertViewHas('promoDiscount', 28000);
        $this->deleteJson(route('booking.promo.remove'))->assertOk()->assertSessionMissing('booking.promo_code')->assertSessionMissing('promotion.preferred_code');
        $this->get(route('booking.payment', $showtime))->assertViewHas('promoDiscount', 0);
    }

    public function test_invalid_codes_keep_previous_selection_and_expired_holds_cannot_apply(): void
    {
        $valid = $this->promo();
        $showtime = $this->booking();
        $this->postJson(route('booking.promo.apply'), ['code' => $valid->code, 'showtime_id' => $showtime->id])->assertOk();
        foreach ([['usage_limit' => 0], ['status' => 'expired'], ['end_date' => today()->subDay()], ['start_date' => today()->addDay()]] as $data) {
            $promo = $this->promo($data);
            $this->postJson(route('booking.promo.apply'), ['code' => $promo->code, 'showtime_id' => $showtime->id])->assertUnprocessable()->assertSessionHas('booking.promo_code', $valid->code);
        }
        $this->travel(11)->minutes();
        $this->postJson(route('booking.promo.apply'), ['code' => $valid->code, 'showtime_id' => $showtime->id])->assertUnprocessable();
        $this->assertEquals(2, $valid->fresh()->usage_limit);
    }

    public function test_successful_payment_saves_discounted_invoice_and_payments_and_consumes_exactly_once(): void
    {
        $promo = $this->promo(['value' => 35, 'usage_limit' => 1]);
        $showtime = $this->booking(3);
        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay', 'promo_code' => $promo->code, 'total' => 1]);
        $url = $response->headers->get('Location');
        $this->get($url)->assertOk()->assertViewHas('success', true)->assertViewHas('promoDiscount', 70000)->assertViewHas('grandTotal', 130000);
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promo->id, 'total_amount' => 130000]);
        $this->assertEquals(130000, Payment::sum('amount'));
        $this->assertDatabaseCount('tickets', 3);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(Order::first()->id, Ticket::first()->order_id);
        $this->assertSame(Order::first()->qr_token, Ticket::first()->qr_code);
        $this->assertSame(1, Ticket::query()->distinct()->count('qr_code'));
        $this->assertGreaterThanOrEqual(35, strlen(Ticket::first()->qr_code));
        $this->assertEquals(0, $promo->fresh()->usage_limit);
        $this->get($url)->assertViewHas('success', true)->assertViewHas('bookingCode', Order::first()->receiptCode());
        $this->assertDatabaseCount('invoices', 1);
        $this->assertEquals(0, $promo->fresh()->usage_limit);
    }

    public function test_online_combo_selection_saves_items_for_food_checkin(): void
    {
        $showtime = $this->booking();
        $combo = FoodItem::create(['name' => 'Combo online', 'price' => 39000, 'status' => 'available',
            'components' => [['name' => 'Bắp online', 'quantity' => 1], ['name' => 'Nước online', 'quantity' => 2]]]);
        $this->get(route('booking.combo', $showtime))->assertOk()->assertSee('Combo online');
        $this->get(route('booking.payment', ['showtime' => $showtime, 'items' => [$combo->id => 11]]))
            ->assertSessionHasErrors('items.'.$combo->id);
        $this->get(route('booking.payment', [
            'showtime' => $showtime, 'items' => [$combo->id => 2], 'combo_total' => 1,
        ]))->assertOk()->assertViewHas('comboTotal', 78000);
        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay']);
        $this->get(route('booking.payment', ['showtime' => $showtime, 'combo_total' => 0]))->assertOk();
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertViewHas('success', true)->assertSee('QR nhận bắp nước')
            ->assertViewHas('bookingCode', fn ($code) => $code === Order::firstOrFail()->receiptCode())
            ->assertViewHas('foodPickupCode', fn ($code) => $code === Order::firstOrFail()->receiptCode());

        $order = FoodOrder::firstOrFail();
        $this->assertSame(Ticket::first()->id, $order->ticket_id);
        $this->assertSame(Ticket::first()->order_id, $order->order_id);
        $this->assertSame(Ticket::first()->qr_code, $order->pickup_code);
        $this->assertEquals(78000, $order->payment?->amount);
        $this->assertEquals(60000, Ticket::firstOrFail()->payment?->amount);
        $this->assertEquals(78000, $order->total_price);
        $this->assertDatabaseHas('food_order_items', [
            'food_order_id' => $order->id, 'food_item_id' => $combo->id, 'quantity' => 2, 'price' => 39000,
        ]);
        $this->assertSame('Combo online', $order->items()->firstOrFail()->product_name);
        $this->assertSame('Nước online', $order->items()->firstOrFail()->components_snapshot[1]['name']);
        $this->assertTrue($order->isPaid());
        $this->get(route('customer.tickets'))->assertOk()->assertSee($order->order->receiptCode());
    }

    public function test_expiring_or_exhausting_a_code_before_payment_stops_purchase_without_charging_full_price(): void
    {
        $promo = $this->promo(['usage_limit' => 1]);
        $showtime = $this->booking();
        $this->postJson(route('booking.promo.apply'), ['code' => $promo->code, 'showtime_id' => $showtime->id])->assertOk();
        $promo->update(['usage_limit' => 0]);
        $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay', 'promo_code' => $promo->code])->assertRedirect(route('booking.payment', $showtime))->assertSessionHas('error');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_failed_gateway_and_exhaustion_after_redirect_do_not_create_tickets(): void
    {
        $promo = $this->promo(['usage_limit' => 1]);
        $showtime = $this->booking();
        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay', 'promo_code' => $promo->code]);
        $url = $response->headers->get('Location');
        $this->get(str_replace('resultCode=0', 'resultCode=1', $url))->assertForbidden();
        $this->assertEquals(1, $promo->fresh()->usage_limit);
        $promo->update(['usage_limit' => 0]);
        $this->get($url)->assertViewHas('success', false);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_momo_simulation_uses_server_price_and_does_not_consume_promotion_before_commit(): void
    {
        config(['services.momo.mode' => 'gateway']);
        Http::preventStrayRequests();
        Http::fake();
        $promo = $this->promo(['type' => 'fixed', 'value' => 25000, 'usage_limit' => 1]);
        $showtime = $this->booking();

        $response = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'momo', 'promo_code' => $promo->code, 'combo_total' => 999999, 'total' => 1,
        ]);
        $response->assertRedirect()->assertSessionHas('booking.pending_payment.mode', 'demo');
        $this->assertEquals(1, $promo->fresh()->usage_limit);
        Http::assertNothingSent();

        $this->get($response->headers->get('Location'))->assertViewHas('grandTotal', 55000);
        $this->assertEquals(0, $promo->fresh()->usage_limit);
    }

    public function test_demo_momo_finishes_with_discount_without_contacting_or_charging_a_gateway(): void
    {
        config(['services.momo.mode' => 'demo', 'services.momo.partner_code' => '', 'services.momo.access_key' => '', 'services.momo.secret_key' => '']);
        Http::preventStrayRequests();
        Http::fake();
        $promo = $this->promo(['value' => 35, 'usage_limit' => 1]);
        $showtime = $this->booking(3);
        $this->get(route('booking.payment', $showtime))->assertOk()->assertSee('MoMo đang ở chế độ mô phỏng')->assertViewHas('momoDemo', true);
        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'momo', 'promo_code' => $promo->code, 'total' => 1, 'momo_mode' => 'gateway']);
        $response->assertRedirect()->assertSessionHas('booking.pending_payment.mode', 'demo');
        Http::assertNothingSent();
        $this->assertEquals(1, $promo->fresh()->usage_limit);
        $this->get($response->headers->get('Location'))->assertOk()->assertViewHas('success', true)->assertViewHas('demoPayment', true)
            ->assertViewHas('grandTotal', 130000)->assertSee('Không có tiền được trừ');
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promo->id, 'total_amount' => 130000]);
        $this->assertDatabaseHas('payments', ['method' => 'momo', 'status' => 'paid']);
        $this->assertEquals(130000, Payment::sum('amount'));
        $this->assertEquals(0, $promo->fresh()->usage_limit);
        $this->get($response->headers->get('Location'))->assertViewHas('success', true);
        $this->assertDatabaseCount('invoices', 1);
        Http::assertNothingSent();
    }

    public function test_legacy_gateway_configuration_does_not_send_requests_or_leak_remote_errors(): void
    {
        config(['services.momo.mode' => 'gateway']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['resultCode' => 13, 'message' => 'private remote error'])]);
        $promo = $this->promo(['usage_limit' => 1]);
        $showtime = $this->booking();

        $response = $this->post(route('booking.payment.process', $showtime), [
            'payment_method' => 'momo', 'promo_code' => $promo->code,
        ]);
        $response->assertRedirect()->assertSessionHas('booking.pending_payment.mode', 'demo');
        Http::assertNothingSent();
        $this->get($response->headers->get('Location'))
            ->assertViewHas('success', true)->assertDontSee('private remote error');
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_direct_momo_route_needs_no_credentials_or_network(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Network should not be used'));
        $showtime = $this->booking();

        $response = $this->post(route('booking.payment.momo', $showtime));
        $response->assertRedirect()->assertSessionHas('booking.pending_payment.mode', 'demo');
        Http::assertNothingSent();
        $this->get($response->headers->get('Location'))->assertViewHas('success', true);
        $this->assertDatabaseHas('payments', ['method' => 'momo', 'status' => 'paid']);
    }

    public function test_online_demo_payment_is_unavailable_in_production(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        app()->instance('env', 'production');
        config(['app.env' => 'production']);
        Http::preventStrayRequests();
        Http::fake();
        $showtime = $this->booking();

        $this->get(route('booking.payment', $showtime))
            ->assertViewHas('momoDemo', false)->assertSee('Hiện chưa có phương thức thanh toán khả dụng');
        $this->postJson(route('booking.payment.process', $showtime), ['payment_method' => 'momo'])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('tickets', 0);
        Http::assertNothingSent();
    }

    public function test_a_usage_failure_rolls_back_all_ticket_invoice_and_payment_writes(): void
    {
        $promo = $this->promo(['usage_limit' => 1]);
        $showtime = $this->booking();
        $response = $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay', 'promo_code' => $promo->code]);
        $this->partialMock(\App\Services\PromotionService::class, function ($mock) {
            $mock->shouldReceive('consume')->once()->andThrow(\Illuminate\Validation\ValidationException::withMessages(['promo_code' => 'Mã vừa hết lượt.']));
        });
        $this->get($response->headers->get('Location'))->assertViewHas('success', false);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('food_orders', 0);
        $this->assertEquals(1, $promo->fresh()->usage_limit);
    }

    public function test_fixed_discount_is_capped_at_order_total_and_admin_validates_percent_and_normalizes_code(): void
    {
        $promo = $this->promo(['type' => 'fixed', 'value' => 100000]);
        $this->assertSame(80000, $promo->discountFor(80000));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $data = ['name' => 'Ưu đãi mới', 'code' => ' newcode ', 'type' => 'percent', 'value' => 101, 'start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString(), 'status' => 'active'];
        $this->post(route('admin.promotions.store'), $data)->assertSessionHasErrors('value');
        $this->post(route('admin.promotions.store'), array_replace($data, ['value' => 10]))->assertRedirect(route('admin.promotions.index'));
        $this->assertDatabaseHas('promotions', ['code' => 'NEWCODE', 'value' => 10]);
        $this->get(route('admin.promotions.index'))->assertOk()->assertSee('Dùng được khi thanh toán');
    }

    public function test_promotion_minimum_and_discount_cap_use_current_order_total(): void
    {
        $promotion = $this->promo(['value' => 50, 'minimum_order_amount' => 90000, 'maximum_discount_amount' => 12000]);

        $this->assertFalse($promotion->appliesTo(80000, null));
        $this->assertSame(0, $promotion->discountFor(80000));
        $this->assertTrue($promotion->appliesTo(100000, null));
        $this->assertSame(12000, $promotion->discountFor(100000));
    }

    public function test_cinema_restricted_promotion_is_hidden_and_rejected_at_online_checkout(): void
    {
        $showtime = $this->booking();
        $other = Cinema::create(['name' => 'Rạp khác', 'address' => '02 Điện Ảnh', 'city' => 'TP.HCM']);
        $promotion = $this->promo(['code' => 'OTHER-CINEMA', 'cinema_id' => $other->id]);

        $this->get(route('booking.payment', $showtime))
            ->assertOk()->assertViewHas('availablePromos', fn ($items) => ! $items->contains('id', $promotion->id));
        $this->postJson(route('booking.promo.apply'), ['code' => $promotion->code, 'showtime_id' => $showtime->id])
            ->assertUnprocessable()->assertSessionMissing('booking.promo_code');
        $this->post(route('booking.payment.process', $showtime), ['payment_method' => 'onepay', 'promo_code' => $promotion->code])
            ->assertRedirect(route('booking.payment', $showtime))->assertSessionHas('error');
        $this->assertDatabaseCount('tickets', 0);
        $this->assertSame(2, $promotion->fresh()->usage_limit);
    }

    public function test_admin_can_configure_promotion_conditions_and_reject_invalid_cap(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp ưu đãi', 'address' => '03 Điện Ảnh', 'city' => 'TP.HCM']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $data = ['name' => 'Ưu đãi giới hạn', 'code' => 'LIMITED', 'type' => 'percent', 'value' => 50,
            'start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString(), 'status' => 'active',
            'minimum_order_amount' => 90000, 'maximum_discount_amount' => 12000, 'cinema_id' => $cinema->id];

        $this->post(route('admin.promotions.store'), array_replace($data, ['maximum_discount_amount' => -1]))
            ->assertSessionHasErrors('maximum_discount_amount');
        $this->post(route('admin.promotions.store'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotions', ['code' => 'LIMITED', 'minimum_order_amount' => 90000,
            'maximum_discount_amount' => 12000, 'cinema_id' => $cinema->id]);
    }

    public function test_online_checkout_rechecks_minimum_and_cap_before_consuming_code(): void
    {
        $showtime = $this->booking();
        $promotion = $this->promo(['type' => 'percent', 'value' => 50,
            'minimum_order_amount' => 80000, 'maximum_discount_amount' => 12000, 'usage_limit' => 1]);
        $this->postJson(route('booking.promo.apply'), ['code' => $promotion->code, 'showtime_id' => $showtime->id])
            ->assertOk()->assertJsonPath('discount', 12000)->assertJsonPath('total', 68000);

        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $promotion->update(['minimum_order_amount' => 90000]);
        $this->get($response->headers->get('Location'))->assertViewHas('success', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(1, $promotion->fresh()->usage_limit);

        $promotion->update(['minimum_order_amount' => 80000]);
        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $this->get($response->headers->get('Location'))->assertViewHas('success', true)
            ->assertViewHas('grandTotal', 68000);
        $this->assertSame(0, $promotion->fresh()->usage_limit);
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id, 'total_amount' => 68000]);
    }

    public function test_member_gift_rechecks_locked_member_tier_at_payment_commit(): void
    {
        $showtime = $this->booking();
        $member = auth()->user();
        $member->forceFill(['tier_points' => 100])->save();
        $promotion = $this->promo(['is_member_gift' => true, 'min_member_points' => 100]);

        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $member->forceFill(['tier_points' => 0])->save();
        $this->get($response->headers->get('Location'))->assertViewHas('success', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(2, $promotion->fresh()->usage_limit);
    }

    public function test_promotion_condition_migration_refuses_rollback_that_would_erase_configured_rules(): void
    {
        $this->promo(['minimum_order_amount' => 80000]);
        $migration = require database_path('migrations/2026_12_05_000002_add_promotion_order_conditions.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_campaign_budget_must_cover_the_whole_discount(): void
    {
        $promotion = $this->promo(['value' => 50, 'budget_limit_amount' => 40000, 'budget_spent_amount' => 29000]);

        $this->assertFalse($promotion->appliesTo(30000, null));
        $promotion->update(['budget_limit_amount' => 44000]);
        $this->assertTrue($promotion->fresh()->appliesTo(30000, null));
    }

    public function test_online_payment_rechecks_campaign_budget_and_consumes_it_once(): void
    {
        $showtime = $this->booking();
        $promotion = $this->promo(['value' => 50, 'budget_limit_amount' => 40000, 'usage_limit' => 2]);
        $this->postJson(route('booking.promo.apply'), ['code' => $promotion->code, 'showtime_id' => $showtime->id])
            ->assertOk()->assertJsonPath('discount', 40000);

        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $promotion->update(['budget_limit_amount' => 39999]);
        $this->get($response->headers->get('Location'))->assertViewHas('success', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 0, 'usage_limit' => 2]);

        $promotion->update(['budget_limit_amount' => 40000]);
        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $this->get($response->headers->get('Location'))->assertViewHas('success', true)->assertViewHas('grandTotal', 40000);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 40000, 'usage_limit' => 1]);
    }

    public function test_admin_cannot_lower_campaign_budget_below_already_spent_amount(): void
    {
        $promotion = $this->promo(['budget_limit_amount' => 50000, 'budget_spent_amount' => 30000]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $data = ['name' => $promotion->name, 'code' => $promotion->code, 'type' => 'percent', 'value' => 20,
            'start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString(),
            'status' => 'active', 'budget_limit_amount' => 29999];

        $this->put(route('admin.promotions.update', $promotion), $data)->assertSessionHasErrors('budget_limit_amount');
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_limit_amount' => 50000, 'budget_spent_amount' => 30000]);
        $this->put(route('admin.promotions.update', $promotion), array_replace($data, ['budget_limit_amount' => 30000]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_limit_amount' => 30000, 'budget_spent_amount' => 30000]);
    }

    public function test_budget_migration_refuses_rollback_after_a_campaign_has_spent_money(): void
    {
        $this->promo(['budget_limit_amount' => 50000, 'budget_spent_amount' => 10000]);
        $migration = require database_path('migrations/2026_12_05_000003_add_promotion_budget.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_atomic_budget_consume_rejects_a_second_discount_using_a_stale_promotion_model(): void
    {
        $promotion = $this->promo(['budget_limit_amount' => 30000, 'usage_limit' => 2]);
        $service = app(\App\Services\PromotionService::class);

        $service->consume($promotion, 20000);
        try {
            $service->consume($promotion, 20000);
            $this->fail('Second redemption should be rejected when the remaining budget is too small.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('promo_code', $exception->errors());
        }
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 20000, 'usage_limit' => 1]);
    }

    public function test_budget_exhausted_promotion_appears_in_admin_exhausted_filter(): void
    {
        $exhausted = $this->promo(['code' => 'BUDGET-END', 'budget_limit_amount' => 20000, 'budget_spent_amount' => 20000]);
        $available = $this->promo(['code' => 'BUDGET-OPEN', 'budget_limit_amount' => 50000, 'budget_spent_amount' => 20000]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->get(route('admin.promotions.index', ['status' => 'exhausted']))
            ->assertOk()->assertSee($exhausted->code)->assertDontSee($available->code)
            ->assertSee('Ngân sách');
    }

    public function test_stale_admin_budget_form_cannot_restore_a_promotion_use_consumed_during_checkout(): void
    {
        $promotion = $this->promo(['usage_limit' => 5, 'budget_limit_amount' => 50000]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.promotions.edit', $promotion))
            ->assertOk()->assertSee('name="usage_limit_original" value="5"', false);
        $form = ['name' => $promotion->name, 'code' => $promotion->code, 'type' => 'percent', 'value' => 20,
            'start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString(),
            'status' => 'active', 'usage_limit' => 5, 'usage_limit_original' => 5, 'budget_limit_amount' => 60000];

        app(\App\Services\PromotionService::class)->consume($promotion, 10000);
        $this->put(route('admin.promotions.update', $promotion), $form)->assertSessionHasErrors('usage_limit');
        Storage::fake('public');
        $this->put(route('admin.promotions.update', $promotion), array_replace($form,
            ['thumbnail' => UploadedFile::fake()->image('stale.png')]))->assertSessionHasErrors('usage_limit');
        $this->assertSame([], Storage::disk('public')->allFiles('promotions'));
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_limit' => 4,
            'budget_limit_amount' => 50000, 'budget_spent_amount' => 10000]);

        $this->put(route('admin.promotions.update', $promotion), array_replace($form,
            ['usage_limit_original' => 4, 'usage_limit' => 6]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_limit' => 6,
            'budget_limit_amount' => 60000, 'budget_spent_amount' => 10000]);
    }

    public function test_zero_discount_does_not_write_a_redemption_or_touch_campaign_timestamp(): void
    {
        $promotion = $this->promo(['usage_limit' => null, 'budget_limit_amount' => null]);
        $this->assertFalse($promotion->appliesTo(0, null));
        \Illuminate\Support\Facades\DB::table('promotions')->where('id', $promotion->id)
            ->update(['updated_at' => now()->subDay()]);
        $before = $promotion->fresh()->updated_at->toDateTimeString();

        app(\App\Services\PromotionService::class)->consume($promotion, 0);

        $this->assertSame($before, $promotion->fresh()->updated_at->toDateTimeString());
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 0, 'usage_limit' => null]);
    }

    public function test_stackable_promotion_quotes_and_commits_member_and_voucher_discounts_separately(): void
    {
        $showtime = $this->booking();
        $member = auth()->user();
        $member->forceFill(['tier_points' => 3000])->save();
        $this->actingAs($member->fresh());
        $promotion = $this->promo(['code' => 'STACK20', 'value' => 20,
            'stack_with_membership' => true, 'minimum_order_amount' => 80000,
            'budget_limit_amount' => 15000, 'usage_limit' => 1]);

        $this->get(route('booking.payment', $showtime))->assertOk()
            ->assertViewHas('memberDiscount', 8000)->assertViewHas('promoDiscount', 8000)
            ->assertViewHas('appliedPromo', null);
        $this->postJson(route('booking.promo.apply'), ['code' => $promotion->code, 'showtime_id' => $showtime->id])
            ->assertOk()->assertJsonPath('discount', 22400)->assertJsonPath('promo_discount', 14400)
            ->assertJsonPath('member_discount', 8000)->assertJsonPath('total', 57600);
        $this->get(route('booking.payment', $showtime))->assertViewHas('promoDiscount', 22400);

        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay', 'promo_code' => $promotion->code]);
        $this->get($response->headers->get('Location'))->assertViewHas('success', true)->assertViewHas('grandTotal', 57600);
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id, 'membership_discount' => 8000,
            'promotion_discount_amount' => 14400, 'promotion_stacked' => 1, 'total_amount' => 57600]);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 14400, 'usage_limit' => 0]);
        $this->assertEquals(57600, Payment::sum('amount'));
        $this->assertEquals(43200, Payment::whereNotNull('ticket_id')->sum('amount'));
        $this->assertEquals(14400, Payment::whereNotNull('food_order_id')->sum('amount'));
        $report = app(RevenueReportService::class)->build([
            'from' => today()->toDateString(), 'to' => today()->toDateString(),
            'movie_id' => null, 'cinema_id' => null,
        ]);
        $this->assertEquals(43200, $report['summary']['revenue']);
        $this->assertEquals(14400, $report['summary']['food_revenue']);
        $this->assertEquals(57600, $report['summary']['total_revenue']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.tickets.show', Ticket::firstOrFail()))->assertOk()
            ->assertSee('Ưu đãi thành viên')->assertSee('-8.000 đ')
            ->assertSee('Mã STACK20')->assertSee('-14.400 đ');
    }

    public function test_fractional_component_quote_never_exceeds_amount_due_or_creates_negative_food_payment(): void
    {
        $quote = app(\App\Services\PromotionService::class)->quote(null, null, 100.49, 0, null);
        $this->assertEquals(100, $quote['amount_due']);
        $this->assertEquals(100, $quote['ticket_due']);
        $this->assertEquals(0, $quote['food_due']);

        $withFood = app(\App\Services\PromotionService::class)->quote(null, null, 100.49, 50.49, null);
        $this->assertGreaterThanOrEqual(0, $withFood['ticket_due']);
        $this->assertGreaterThanOrEqual(0, $withFood['food_due']);
        $this->assertEquals($withFood['amount_due'], $withFood['ticket_due'] + $withFood['food_due']);
    }

    public function test_online_order_allocates_each_seats_actual_price_for_a_partial_refund(): void
    {
        $showtime = $this->booking(2);
        Seat::where('room_id', $showtime->room_id)->where('seat_number', 2)
            ->update(['extra_price' => 20000]);
        $this->get(route('booking.payment', $showtime))->assertOk();

        $response = $this->post(route('booking.payment.process', $showtime),
            ['payment_method' => 'onepay']);
        $this->get($response->headers->get('Location'))->assertViewHas('success', true)
            ->assertViewHas('grandTotal', 160000);

        $first = Ticket::with('payment')->whereHas('seat', fn ($query) => $query->where('seat_number', 1))->firstOrFail();
        $second = Ticket::with('payment')->whereHas('seat', fn ($query) => $query->where('seat_number', 2))->firstOrFail();
        $this->assertEquals(60000, $first->price);
        $this->assertEquals(80000, $second->price);
        $this->assertEquals(60000, $first->payment->amount);
        $this->assertEquals(80000, $second->payment->amount);
        $this->assertEquals(140000, Payment::whereNotNull('ticket_id')->sum('amount'));
        $this->assertEquals(20000, Payment::whereNotNull('food_order_id')->sum('amount'));
        $this->assertEquals(160000, Payment::sum('amount'));
    }

    public function test_higher_priority_promotion_is_recommended_before_larger_discount(): void
    {
        $recommended = $this->promo(['code' => 'PRIORITY-10', 'value' => 10, 'priority' => 50]);
        $larger = $this->promo(['code' => 'PRIORITY-20', 'value' => 20, 'priority' => 0]);
        $showtime = $this->booking();

        $this->get(route('booking.payment', $showtime))->assertOk()
            ->assertViewHas('availablePromos', fn ($items) => $items->first()->id === $recommended->id
                && $items->last()->id === $larger->id)
            ->assertSee('Được đề xuất');
    }

    public function test_admin_can_set_stacking_and_priority_without_changing_old_promotions(): void
    {
        $old = $this->promo(['code' => 'OLD-DEFAULT']);
        $this->assertFalse($old->stack_with_membership);
        $this->assertSame(0, $old->priority);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $data = ['name' => 'Ưu đãi cộng dồn', 'code' => 'STACK-ADMIN', 'type' => 'percent', 'value' => 20,
            'start_date' => today()->toDateString(), 'end_date' => today()->addDay()->toDateString(), 'status' => 'active',
            'stack_with_membership' => 1, 'priority' => 50];

        $this->post(route('admin.promotions.store'), array_replace($data, ['priority' => 10000]))
            ->assertSessionHasErrors('priority');
        $this->post(route('admin.promotions.store'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotions', ['code' => 'STACK-ADMIN', 'stack_with_membership' => 1, 'priority' => 50]);
        $this->get(route('admin.promotions.index'))->assertOk()->assertSee('Ưu tiên 50')->assertSee('Cộng dồn ưu đãi hạng');
        $stacked = Promotion::where('code', 'STACK-ADMIN')->firstOrFail();
        $this->put(route('admin.promotions.update', $stacked), array_diff_key($data, ['stack_with_membership' => true]))
            ->assertSessionHasNoErrors();
        $this->assertTrue($stacked->fresh()->stack_with_membership);
    }

    public function test_stacking_migration_refuses_rollback_after_policy_or_invoice_snapshot_is_used(): void
    {
        $this->promo(['stack_with_membership' => true, 'priority' => 20]);
        $migration = require database_path('migrations/2026_12_05_000004_add_promotion_stacking_priority.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
