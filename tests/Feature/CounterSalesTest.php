<?php

namespace Tests\Feature;

use App\Models\{CashierShift, Cinema, FoodItem, FoodOrder, Invoice, MembershipLevel, Movie, Order, Payment, PaymentMethod, Promotion, Room, Seat, Showtime, Ticket, TicketPriceRule, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use App\Services\RevenueReportService;
use App\Support\MoneyAmount;
use Tests\TestCase;

class CounterSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_counter_rejects_products_marked_sold_out_or_paused(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $product = FoodItem::create(['name' => 'Combo khóa bán', 'price' => 35000, 'status' => 'out_of_stock']);

        foreach (['out_of_stock', 'unavailable'] as $status) {
            $product->update(['status' => $status]);
            $this->postCounterFood([
                'sale_token' => (string) Str::uuid(),
                'items' => [$product->id => 1],
                'customer_type' => 'guest',
            ])->assertSessionHasErrors('items');
        }

        $this->assertDatabaseCount('food_orders', 0);
    }

    public function test_ticket_sale_screen_only_sells_tickets_and_food_has_its_own_page(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $this->openTestShift($staff->cinema_id);
        $product = FoodItem::create(['name' => 'Combo POS thử', 'price' => 35000, 'status' => 'available']);

        $this->get(route('admin.tickets.create'))
            ->assertOk()
            ->assertSee('Bán vé tại quầy')
            ->assertDontSee('name="sale_mode" value="food"', false)
            ->assertDontSee('data-food-only-url=', false)
            ->assertSee('name="items['.$product->id.']"', false);
        $this->get(route('admin.food-orders.index'))->assertOk()
            ->assertSee('href="'.route('admin.food-orders.create').'"', false);

        $this->post(route('admin.tickets.store'), [
            'sale_mode' => 'food',
            'sale_token' => (string) Str::uuid(),
            'items' => [$product->id => 1],
            'cash_received' => 35000,
        ])->assertSessionHasErrors('sale_mode');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_counter_pos_exposes_exact_food_unit_cents_for_preview(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        FoodItem::create(['name' => 'Combo giá lẻ xu', 'price' => '50000.10', 'status' => 'available']);

        $this->get(route('admin.tickets.create'))->assertOk()
            ->assertSee('data-price-cents="5000010"', false);
    }

    public function test_counter_pos_guest_description_matches_the_selected_sale_mode(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);

        $this->get(route('admin.tickets.create'))
            ->assertOk()
            ->assertSee('Bán vé không cần tài khoản');

        $this->get(route('admin.tickets.create', ['sale_mode' => 'food']))
            ->assertOk()
            ->assertSee('Bán vé không cần tài khoản')
            ->assertDontSee('Chỉ bắp nước');
    }

    private function staff(): User
    {
        $cinema = Cinema::first() ?? Cinema::create(['name' => 'Rạp thu ngân thử', 'address' => 'A', 'city' => 'HCM']);

        return User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
    }

    private function postCounterTicket(array $data)
    {
        $this->openTestShift(auth()->user()?->cinema_id ?: Showtime::find($data['showtime_id'] ?? null)?->room?->cinema_id);
        return $this->post(route('admin.tickets.store'), $data + ['cash_received' => 10000000]);
    }

    private function postCounterFood(array $data)
    {
        $this->openTestShift(auth()->user()?->cinema_id ?: Cinema::first()?->id);
        return $this->post(route('admin.food-orders.store'), $data + ['cash_received' => 10000000]);
    }

    private function openTestShift(?int $cinemaId): void
    {
        $actor = auth()->user();
        if (! $actor || ! in_array($actor->role, ['staff', 'manager', 'admin'], true) || ! $cinemaId) return;
        if (! CashierShift::where('cashier_id', $actor->id)->where('active_claim', 1)->exists()) {
            CashierShift::create(['cashier_id' => $actor->id, 'cinema_id' => $cinemaId,
                'opening_cash' => 0, 'opened_at' => now()]);
        }
    }

    private function show(): array
    {
        $cinema = Cinema::create(['name'=>'Rạp thử '.(Cinema::count()+1),'address'=>'A','city'=>'HCM']);
        $room = Room::create(['cinema_id'=>$cinema->id,'name'=>'Phòng 1','type'=>'2D','total_seats'=>2]);
        $movie = Movie::create(['title'=>'Phim thử','duration'=>90,'status'=>'now_showing']);
        $show = Showtime::create(['movie_id'=>$movie->id,'room_id'=>$room->id,'start_time'=>now()->addDay(), 'end_time'=>now()->addDay()->addHours(2),'base_price'=>70000,'status'=>'active']);
        $seats = collect([1,2])->map(fn ($number) => Seat::create(['room_id'=>$room->id,'seat_row'=>'A','seat_number'=>$number,'seat_type'=>'normal','extra_price'=>$number === 2 ? 10000 : 0,'status'=>1]));
        return [$show, $seats];
    }

    private function promotion(array $changes = []): Promotion
    {
        return Promotion::create(array_replace([
            'name'=>'Khuyến mãi tại quầy', 'code'=>'COUNTER'.(Promotion::count() + 1),
            'type'=>'percent', 'value'=>20, 'start_date'=>today(), 'end_date'=>today()->addWeek(),
            'status'=>'active', 'usage_limit'=>2,
        ], $changes));
    }

    public function test_standalone_food_member_promotion_records_invoice_and_stars_only_once(): void
    {
        $staff = $this->staff();
        $member = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion(['type' => 'fixed', 'value' => 10000]);
        $product = FoodItem::create(['name' => 'Combo thành viên', 'price' => 50000, 'status' => 'available']);
        $this->actingAs($staff);
        $token = (string) Str::uuid();
        $payload = [
            'sale_token' => $token, 'items' => [$product->id => 1],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'quoted_amount' => 40000,
            'payment_method' => 'cash', 'cash_received' => 50000,
        ];

        $this->postCounterFood($payload)->assertRedirect();
        $sale = Order::sole();
        $food = FoodOrder::sole();
        $payment = Payment::sole();
        $invoice = Invoice::sole();
        $this->assertSame($member->id, $sale->user_id);
        $this->assertSame($member->id, $food->user_id);
        $this->assertNull($invoice->ticket_id);
        $this->assertSame($sale->id, $invoice->order_id);
        $this->assertSame($promotion->id, $invoice->promotion_id);
        $this->assertEquals(40000, $sale->total_amount);
        $this->assertEquals(40000, $food->total_price);
        $this->assertEquals(40000, $payment->amount);
        $this->assertEquals(10000, $sale->cash_change);
        $this->assertSame(1, $promotion->fresh()->usage_limit);
        $this->assertGreaterThan(0, $invoice->fresh()->points_earned);
        $this->assertSame($invoice->points_earned, (int) $member->fresh()->points);
        $this->get(route('admin.food-orders.show', $food))->assertOk()
            ->assertSee($invoice->invoice_code)
            ->assertSee('Mã '.$promotion->code)
            ->assertSee('Stars đã cộng');

        $this->postCounterFood($payload)->assertRedirect(route('admin.food-orders.show', $food));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('food_orders', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame(1, $promotion->fresh()->usage_limit);
        $this->assertSame($invoice->points_earned, (int) $member->fresh()->points);
    }

    public function test_paid_standalone_food_receipt_prints_snapshot_and_pickup_qr(): void
    {
        $staff = $this->staff();
        $member = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion(['type' => 'fixed', 'value' => 10000]);
        $product = FoodItem::create(['name' => 'Combo trước khi đổi tên', 'price' => 50000, 'status' => 'available']);
        $this->actingAs($staff);
        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'quoted_amount' => 40000,
            'payment_method' => 'cash', 'cash_received' => 50000,
        ])->assertRedirect();
        $food = FoodOrder::sole();
        $product->update(['name' => 'Tên mới', 'price' => 70000]);

        $this->get(route('admin.food-orders.show', $food))->assertOk()
            ->assertSee(route('admin.food-orders.receipt', $food));
        $this->get(route('admin.food-orders.receipt', $food))->assertOk()
            ->assertSee('Phiếu nhận bắp nước')
            ->assertSee($food->receiptCode())
            ->assertSee('QR nhận bắp nước')
            ->assertSee('Combo trước khi đổi tên')
            ->assertDontSee('Tên mới')
            ->assertSee('50.000 đ')
            ->assertSee('Mã '.$promotion->code)
            ->assertSee('−10.000 đ')
            ->assertSee('40.000 đ')
            ->assertSee('Tiền thối')
            ->assertSee('10.000 đ')
            ->assertSee('data-receipt-print', false)
            ->assertDontSee('Giá vốn chuẩn');
    }

    public function test_standalone_food_paid_retry_remains_ready_and_receipt_uses_paid_attempt(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $product = FoodItem::create(['name' => 'Combo thanh toán lại', 'price' => 35000, 'status' => 'available']);
        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'cash_received' => 35000,
        ])->assertRedirect();
        $food = FoodOrder::sole();
        $food->payment->update(['status' => 'failed']);
        Payment::create(['order_id' => $food->order_id, 'food_order_id' => $food->id,
            'amount' => 35000, 'method' => 'bank_transfer', 'status' => 'paid', 'paid_at' => now()]);

        $this->assertTrue($food->fresh()->isReadyForPickup());
        $this->get(route('admin.food-orders.index', ['view' => 'ready']))
            ->assertOk()->assertViewHas('orders', fn ($orders) => $orders->total() === 1);
        $this->get(route('admin.food-orders.show', $food))
            ->assertOk()->assertSee('Đã thanh toán')->assertSee(route('admin.food-orders.receipt', $food));
        $this->get(route('admin.food-orders.receipt', $food))
            ->assertOk()->assertSee('Ngân hàng')->assertSee('35.000 đ');
        $this->post(route('admin.food-orders.fulfill', $food))->assertSessionHas('success');
        $this->assertNotNull($food->fresh()->fulfilled_at);
    }

    public function test_standalone_food_receipt_respects_cinema_and_payment_scope(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $product = FoodItem::create(['name' => 'Combo kiểm quyền phiếu', 'price' => 35000, 'status' => 'available']);
        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'cash_received' => 35000,
        ])->assertRedirect();
        $food = FoodOrder::sole();

        $otherCinema = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $otherStaff = User::factory()->create(['role' => 'staff', 'cinema_id' => $otherCinema->id]);
        $this->actingAs($otherStaff)->get(route('admin.food-orders.receipt', $food))->assertForbidden();

        $food->payment->update(['status' => 'pending']);
        $this->actingAs($staff)->get(route('admin.food-orders.receipt', $food))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'customer']))
            ->get(route('admin.food-orders.receipt', $food))->assertForbidden();
    }

    public function test_counter_receipt_is_hidden_when_legacy_snapshot_or_payment_evidence_is_incomplete(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $product = FoodItem::create(['name' => 'Combo cần đối soát', 'price' => 35000, 'status' => 'available']);
        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'cash_received' => 35000,
        ])->assertRedirect();
        $food = FoodOrder::sole();
        $receiptUrl = route('admin.food-orders.receipt', $food);

        $originalOrderId = $food->order_id;
        $food->update(['order_id' => null]);
        $this->get(route('admin.food-orders.show', $food))->assertOk()->assertDontSee($receiptUrl);
        $this->get($receiptUrl)->assertNotFound();

        $food->update(['order_id' => $originalOrderId]);
        $food->payment->update(['amount' => 30000]);
        $this->get(route('admin.food-orders.show', $food))->assertOk()->assertDontSee($receiptUrl);
        $this->get($receiptUrl)->assertNotFound();

        $food->payment->update(['amount' => 35000]);
        $food->items()->firstOrFail()->update(['product_name' => null]);
        $product->update(['name' => 'Tên danh mục hiện tại']);
        $this->get(route('admin.food-orders.show', $food))->assertOk()->assertDontSee($receiptUrl);
        $this->get($receiptUrl)->assertNotFound();
    }

    public function test_standalone_food_rejects_stale_member_quote_without_charging_or_consuming_promotion(): void
    {
        $staff = $this->staff();
        $member = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion(['type' => 'fixed', 'value' => 10000]);
        $product = FoodItem::create(['name' => 'Combo đổi giá', 'price' => 50000, 'status' => 'available']);
        $this->actingAs($staff);

        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'quoted_amount' => 30000,
            'payment_method' => 'cash', 'cash_received' => 50000,
        ])->assertSessionHasErrors('quoted_amount');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertSame(2, $promotion->fresh()->usage_limit);
    }

    public function test_standalone_food_fully_discounted_order_needs_no_enabled_cash_method(): void
    {
        $staff = $this->staff();
        $member = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion(['code' => 'FREE-FOOD', 'type' => 'fixed', 'value' => 50000,
            'usage_limit' => 1, 'budget_limit_amount' => 50000]);
        $product = FoodItem::create(['name' => 'Combo miễn phí', 'price' => 50000, 'status' => 'available']);
        PaymentMethod::where('code', 'cash')->firstOrFail()->update(['is_enabled' => false]);
        $this->actingAs($staff);

        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'quoted_amount' => 0,
            'payment_method' => 'cash', 'cash_received' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('payments', ['amount' => 0, 'method' => 'complimentary', 'status' => 'paid']);
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id,
            'promotion_discount_amount' => 50000, 'total_amount' => 0]);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_limit' => 0,
            'budget_spent_amount' => 50000]);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_standalone_food_bank_transfer_uses_configured_qr_without_touching_cash_drawer(): void
    {
        $staff = $this->staff();
        $product = FoodItem::create(['name' => 'Combo chuyển khoản', 'price' => 50000, 'status' => 'available']);
        PaymentMethod::where('code', 'cash')->firstOrFail()->update(['is_enabled' => false]);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);
        $this->actingAs($staff);
        $this->openTestShift($staff->cinema_id);
        $this->get(route('admin.food-orders.create'))->assertOk()
            ->assertSee('value="bank_transfer"', false)
            ->assertSee('img.vietqr.io/image/970415-113366668888');

        $token = (string) Str::uuid();
        $form = [
            'sale_mode' => 'food', 'sale_token' => $token, 'items' => [$product->id => 1],
            'quoted_amount' => 50000, 'payment_method' => 'bank_transfer',
            'transfer_amount' => 50000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ];
        $this->postCounterFood($form)->assertRedirect();
        $order = Order::sole();
        $this->assertSame('bank_transfer', Payment::sole()->method);
        $this->assertEquals(50000, $order->total_amount);
        $this->assertNull($order->cash_received);
        $this->assertNull($order->cash_change);
        $this->assertEquals(0, CashierShift::sole()->expectedCash());
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('tickets', 0);
        $this->get(route('admin.food-orders.show', FoodOrder::sole()))->assertOk()
            ->assertSee('Ngân hàng')->assertDontSee('bank_transfer');
        $this->postCounterFood($form)->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_standalone_food_bank_transfer_rejects_unconfirmed_stale_or_changed_qr(): void
    {
        $this->actingAs($this->staff());
        $product = FoodItem::create(['name' => 'Combo cần xác nhận', 'price' => 50000, 'status' => 'available']);
        $method = PaymentMethod::where('code', 'bank_transfer')->firstOrFail();
        $method->update(['bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true]);
        $form = [
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'quoted_amount' => 50000, 'payment_method' => 'bank_transfer',
            'transfer_amount' => 50000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ];
        $this->postCounterFood(array_diff_key($form, ['transfer_confirmed' => true]))
            ->assertSessionHasErrors('transfer_confirmed');
        $this->postCounterFood(array_replace($form, ['transfer_amount' => 49999]))
            ->assertSessionHasErrors('transfer_amount');
        $method->update(['bank_account' => '998877665544']);
        $this->postCounterFood($form)->assertSessionHasErrors('transfer_bank_account');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_standalone_food_bank_transfer_rejects_fractional_vnd_that_qr_cannot_represent(): void
    {
        $this->actingAs($this->staff());
        $product = FoodItem::create(['name' => 'Combo lẻ xu', 'price' => '50000.10', 'status' => 'available']);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);
        $this->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$product->id => 1],
            'payment_method' => 'bank_transfer', 'quoted_amount' => 50000,
            'transfer_amount' => 50000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ])->assertSessionHasErrors('transfer_amount');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_counter_sale_requotes_an_active_ticket_price_rule(): void
    {
        [$show, $seats] = $this->show();
        TicketPriceRule::create(['name' => 'Giá quầy', 'priority' => 5, 'effect' => 'fixed_price',
            'amount' => '50000.00', 'conditions' => ['cinema_id' => $show->room->cinema_id], 'active' => true]);
        $this->actingAs($this->staff());

        $this->get(route('admin.tickets.create', ['showtime_id' => $show->id]))
            ->assertOk()->assertSee('data-price="50000"', false);
        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
        ])->assertRedirect();
        $this->assertEquals(50000, Ticket::sole()->price);
        $this->assertEquals(50000, Payment::sole()->amount);
    }

    public function test_counter_ticket_snapshots_allocate_the_actual_paid_discount_per_seat(): void
    {
        [$show, $seats] = $this->show();
        $customer = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion();
        $this->actingAs($this->staff());
        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => $seats->pluck('id')->all(),
            'customer_type' => 'member', 'user_id' => $customer->id,
            'promo_code' => $promotion->code, 'sale_token' => (string) Str::uuid(),
            'payment_method' => 'cash',
        ])->assertRedirect();
        $snapshots = Ticket::orderBy('id')->get()->pluck('pricing_snapshot');
        $this->assertCount(2, $snapshots);
        $this->assertSame(15000000, $snapshots->sum('final_price'));
        $this->assertSame(12000000, $snapshots->sum('paid_cents'));
        $this->assertSame(3000000, $snapshots->sum('discount_cents'));
    }

    public function test_counter_member_price_rule_is_returned_for_preview_and_used_at_sale(): void
    {
        [$show, $seats] = $this->show();
        $member = User::factory()->create(['role' => 'customer']);
        TicketPriceRule::create(['name' => 'Giá thành viên', 'priority' => 5, 'effect' => 'fixed_price',
            'amount' => '50000.00', 'conditions' => ['cinema_id' => $show->room->cinema_id, 'audience' => 'member'], 'active' => true]);
        $this->actingAs($this->staff());

        $this->getJson(route('admin.tickets.member-promotions', ['user_id' => $member->id, 'showtime_id' => $show->id]))
            ->assertOk()->assertJsonPath('seat_prices.'.$seats[0]->id, 50000);
        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id,
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
        ])->assertRedirect();
        $this->assertEquals(50000, Ticket::sole()->price);
    }

    public function test_counter_ticket_keeps_the_original_price_rule_snapshot_after_a_rule_changes(): void
    {
        [$show, $seats] = $this->show();
        $rule = TicketPriceRule::create(['name' => 'Giá trước', 'priority' => 5, 'effect' => 'fixed_price',
            'amount' => '50000.00', 'conditions' => ['cinema_id' => $show->room->cinema_id], 'active' => true]);
        $this->actingAs($this->staff());
        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
        ])->assertRedirect();
        $first = Ticket::where('seat_id', $seats[0]->id)->firstOrFail();
        $this->assertSame([$rule->id], $first->pricing_snapshot['rule_ids']);
        $this->assertSame(5000000, $first->pricing_snapshot['base_price']);

        $rule->update(['amount' => '60000.00']);
        $seats[0]->update(['extra_price' => 90000]);
        $this->get(route('admin.tickets.show', $first))->assertOk()
            ->assertSee('Phụ thu ghế</dt><dd>0 đ', false)
            ->assertSee('Giá cơ bản lúc bán</dt><dd>50.000 đ', false);
        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[1]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
        ])->assertRedirect();
        $this->assertSame(5000000, $first->fresh()->pricing_snapshot['base_price']);
        $this->assertSame(6000000, Ticket::where('seat_id', $seats[1]->id)->firstOrFail()->pricing_snapshot['base_price']);
    }

    public function test_counter_refuses_a_stale_cash_preview_when_the_price_rule_changes(): void
    {
        [$show, $seats] = $this->show();
        $rule = TicketPriceRule::create(['name' => 'Giá đang chỉnh', 'priority' => 5,
            'effect' => 'fixed_price', 'amount' => '50000.00', 'active' => true,
            'conditions' => ['cinema_id' => $show->room->cinema_id]]);
        $rule->update(['amount' => '60000.00']);
        $this->actingAs($this->staff());

        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
            'quoted_amount' => 50000,
        ])->assertSessionHasErrors('quoted_amount');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_counter_promotion_checks_cinema_minimum_and_cap_on_server(): void
    {
        [$show, $seats] = $this->show();
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($this->staff());
        $promotion = $this->promotion(['cinema_id' => $show->room->cinema_id,
            'minimum_order_amount' => 70000, 'maximum_discount_amount' => 10000, 'value' => 50]);
        $form = ['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id], 'customer_type' => 'member',
            'user_id' => $customer->id, 'promo_code' => $promotion->code, 'payment_method' => 'cash'];

        $promotion->update(['minimum_order_amount' => 80000]);
        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasErrors('promo_code');
        $promotion->update(['minimum_order_amount' => 70000, 'cinema_id' => Cinema::create(['name' => 'Rạp không áp dụng', 'address' => 'B', 'city' => 'HCM'])->id]);
        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasErrors('promo_code');
        $this->assertDatabaseCount('tickets', 0);
        $promotion->update(['cinema_id' => $show->room->cinema_id]);
        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id, 'total_amount' => 60000]);
        $this->assertSame(1, $promotion->fresh()->usage_limit);
    }

    public function test_counter_sale_rejects_insufficient_campaign_budget_and_consumes_exact_discount(): void
    {
        [$show, $seats] = $this->show();
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($this->staff());
        $promotion = $this->promotion(['value' => 50, 'budget_limit_amount' => 9999]);
        $form = ['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id], 'customer_type' => 'member',
            'user_id' => $customer->id, 'promo_code' => $promotion->code, 'payment_method' => 'cash'];

        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasErrors('promo_code');
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 0, 'usage_limit' => 2]);

        $promotion->update(['maximum_discount_amount' => 10000]);
        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasErrors('promo_code');
        $promotion->update(['budget_limit_amount' => 10000]);
        $this->postCounterTicket($form + ['sale_token' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 10000, 'usage_limit' => 1]);
    }

    public function test_counter_stackable_voucher_uses_the_same_member_and_promo_math_as_online(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name' => 'Combo cộng dồn', 'price' => 20000, 'status' => 'available']);
        $member = User::factory()->create(['role' => 'customer']);
        $member->forceFill(['tier_points' => 3000])->save();
        $promotion = $this->promotion(['code' => 'COUNTER-STACK20', 'value' => 20,
            'stack_with_membership' => true, 'minimum_order_amount' => 90000,
            'budget_limit_amount' => 17000, 'usage_limit' => 1]);
        $this->actingAs($this->staff());

        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id, 'promo_code' => $promotion->code,
            'items' => [$combo->id => 1], 'sale_token' => (string) Str::uuid()])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id,
            'membership_discount' => 9000, 'promotion_discount_amount' => 16200,
            'promotion_stacked' => 1, 'total_amount' => 64800]);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'budget_spent_amount' => 16200, 'usage_limit' => 0]);
        $this->assertEquals(64800, Payment::sum('amount'));
        $this->assertEquals(64800, Ticket::sum('price') + FoodOrder::sum('total_price'));
        $this->get(route('admin.tickets.show', Ticket::firstOrFail()))->assertOk()
            ->assertSee('90.000 đ')->assertSee('Ưu đãi thành viên')
            ->assertSee('-9.000 đ')->assertSee('Mã COUNTER-STACK20')
            ->assertSee('-16.200 đ');
    }

    public function test_counter_member_discount_without_voucher_applies_to_tickets_and_combo(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name' => 'Combo hạng', 'price' => 20000, 'status' => 'available']);
        $member = User::factory()->create(['role' => 'customer']);
        $member->forceFill(['tier_points' => 3000])->save();
        $this->actingAs($this->staff());

        $this->postCounterTicket(['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id, 'items' => [$combo->id => 1],
            'sale_token' => (string) Str::uuid()])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', ['membership_discount' => 9000,
            'promotion_discount_amount' => 0, 'promotion_stacked' => null, 'total_amount' => 81000]);
        $this->assertEquals(81000, Payment::sum('amount'));
        $this->assertEquals(81000, Ticket::sum('price') + FoodOrder::sum('total_price'));
        Invoice::firstOrFail()->update(['promotion_discount_amount' => null]);
        $this->get(route('admin.tickets.show', Ticket::firstOrFail()))->assertOk()
            ->assertSee('Ưu đãi')->assertSee('-9.000 đ');
    }

    public function test_zero_due_counter_sale_records_a_complimentary_receipt_without_a_fake_bank_transfer(): void
    {
        [$show, $seats] = $this->show();
        $member = User::factory()->create(['role' => 'customer']);
        $promotion = $this->promotion(['code' => 'FREE-SEAT', 'type' => 'fixed', 'value' => 70000,
            'usage_limit' => 1, 'budget_limit_amount' => 70000]);
        PaymentMethod::where('code', 'cash')->firstOrFail()->update(['is_enabled' => false]);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'is_enabled' => true, 'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA',
        ]);
        $this->actingAs($this->staff());

        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'payment_method' => 'bank_transfer',
            'transfer_amount' => 70000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
            'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('transfer_amount');
        $this->assertDatabaseCount('orders', 0);

        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promotion->code, 'payment_method' => 'bank_transfer',
            'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('orders', ['total_amount' => 0, 'cash_received' => null, 'cash_change' => null]);
        $this->assertDatabaseHas('payments', ['amount' => 0, 'method' => 'complimentary', 'status' => 'paid']);
        $this->assertDatabaseHas('invoices', ['promotion_id' => $promotion->id,
            'promotion_discount_amount' => 70000, 'total_amount' => 0]);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_limit' => 0,
            'budget_spent_amount' => 70000]);
        $this->assertDatabaseCount('tickets', 1);
        $this->get(route('admin.tickets.show', Ticket::firstOrFail()))->assertOk()
            ->assertSee('Đơn 0 đ (ưu đãi)')->assertSee('-70.000 đ');
        $this->post(route('admin.tickets.status', Ticket::firstOrFail()), [
            'status' => 'cancelled', 'reason' => 'Khách đổi lịch chiếu',
        ])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', Ticket::firstOrFail()->status);
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_food_counter_staff_cannot_access_or_fulfill_another_cinemas_order(): void
    {
        $localCinema = Cinema::create(['name' => 'Rạp địa phương', 'address' => 'A', 'city' => 'HCM']);
        $remoteCinema = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $localOrder = Order::create(['cinema_id' => $localCinema->id, 'source' => 'counter', 'status' => 'paid', 'total_amount' => 20000]);
        $remoteOrder = Order::create(['cinema_id' => $remoteCinema->id, 'source' => 'counter', 'status' => 'paid', 'total_amount' => 20000]);
        $localFood = FoodOrder::create(['order_id' => $localOrder->id, 'total_price' => 20000, 'status' => 'completed']);
        $remoteFood = FoodOrder::create(['order_id' => $remoteOrder->id, 'total_price' => 20000, 'status' => 'completed']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $localCinema->id]);
        $this->actingAs($staff);

        $this->get(route('admin.food-orders.index', ['view' => 'all']))->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 1 && $orders->first()->id === $localFood->id);
        $this->get(route('admin.food-orders.show', $localFood))->assertOk()
            ->assertSee('alt="QR nhận bắp nước '.$localFood->receiptCode().'"', false);
        $this->get(route('admin.food-orders.show', $remoteFood))->assertForbidden();
        $this->post(route('admin.food-orders.fulfill', $remoteFood))->assertForbidden();
        $this->assertNull($remoteFood->fresh()->fulfilled_at);

        $staff->update(['cinema_id' => null]);
        $this->get(route('admin.food-orders.index'))->assertForbidden();
    }

    public function test_cash_tender_records_change_without_inflating_revenue_and_rejects_short_payment(): void
    {
        [$show, $seats] = $this->show();
        $popcorn = FoodItem::create(['name' => 'Bắp thu ngân', 'price' => 35000, 'status' => 'available']);
        $this->actingAs($this->staff());

        $this->post(route('admin.tickets.store'), [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id], 'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('cash_received');

        $this->postCounterTicket( [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'cash_received' => 1000, 'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('cash_received');
        $this->assertDatabaseCount('orders', 0);

        $this->postCounterTicket( [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'items' => [$popcorn->id => 1], 'cash_received' => 200000,
            'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();
        $sale = Order::firstOrFail();
        $this->assertEquals(105000, $sale->total_amount);
        $this->assertEquals(200000, $sale->cash_received);
        $this->assertEquals(95000, $sale->cash_change);
        $this->assertEquals(105000, Payment::sum('amount'));
        $this->get(route('admin.tickets.show', $sale->tickets()->firstOrFail()))
            ->assertOk()->assertSee('Tiền khách đưa')->assertSee('200.000 đ')
            ->assertSee('Tiền thối')->assertSee('95.000 đ');

        $this->post(route('admin.food-orders.store'), [
            'items' => [$popcorn->id => 1], 'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('cash_received');

        $this->postCounterFood( [
            'items' => [$popcorn->id => 1], 'cash_received' => 1000,
            'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('cash_received');
        $this->assertDatabaseCount('orders', 1);

        $this->postCounterFood( [
            'items' => [$popcorn->id => 1], 'cash_received' => 50000,
            'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();
        $foodSale = Order::orderByDesc('id')->firstOrFail();
        $this->assertEquals(35000, $foodSale->total_amount);
        $this->assertEquals(50000, $foodSale->cash_received);
        $this->assertEquals(15000, $foodSale->cash_change);
        $this->assertEquals(140000, Payment::sum('amount'));
        $this->get(route('admin.food-orders.show', $foodSale->foodOrders()->firstOrFail()))
            ->assertOk()->assertSee('Tiền khách đưa')->assertSee('50.000 đ')
            ->assertSee('Tiền thối')->assertSee('15.000 đ');
    }

    public function test_counter_ticket_and_combo_sale_rolls_back_when_tracked_food_is_out_of_stock(): void
    {
        [$show, $seats] = $this->show();
        $staff = $this->staff();
        $this->actingAs($staff);
        $sku = \App\Models\InventoryItem::create(['name' => 'Bắp định lượng', 'unit' => 'gram', 'active' => true]);
        $combo = FoodItem::create(['name' => 'Combo có theo dõi kho', 'price' => 20000, 'status' => 'available']);
        $combo->forceFill(['cost_price' => '12000.50'])->save();
        \App\Models\FoodRecipeIngredient::create([
            'food_item_id' => $combo->id, 'inventory_item_id' => $sku->id, 'quantity_milli' => 1000,
        ]);
        $combo->forceFill(['inventory_recipe_verified_at' => now()])->save();
        $form = ['showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash',
            'items' => [$combo->id => 1]];
        $this->postCounterTicket($form)->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('tickets', 0);

        app(\App\Services\InventoryService::class)->move(
            $staff->cinema_id, $sku->id, 1000, 'receipt', 'qa-ticket-stock-1', $staff->id, 'Nhập bắp');
        $this->postCounterTicket($form)->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, \App\Models\CinemaStock::sole()->quantity_milli);
        $this->assertSame(1000, FoodOrder::sole()->items()->firstOrFail()->recipe_snapshot[0]['total_milli']);
        $this->assertSame('12000.50', FoodOrder::sole()->items()->firstOrFail()->unit_cost_price);
        $combo->forceFill(['cost_price' => '14000.00'])->save();
        $this->assertSame('12000.50', FoodOrder::sole()->items()->firstOrFail()->unit_cost_price);
    }
    public function test_standalone_food_sale_cannot_exceed_tracked_cinema_stock(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff);
        $sku = \App\Models\InventoryItem::create(['name' => 'Ly nước', 'unit' => 'piece', 'active' => true]);
        $drink = FoodItem::create(['name' => 'Nước có theo dõi kho', 'price' => 20000, 'status' => 'available']);
        $drink->forceFill(['cost_price' => '5000.25'])->save();
        \App\Models\FoodRecipeIngredient::create([
            'food_item_id' => $drink->id, 'inventory_item_id' => $sku->id, 'quantity_milli' => 1000,
        ]);
        $drink->forceFill(['inventory_recipe_verified_at' => now()])->save();
        app(\App\Services\InventoryService::class)->move(
            $staff->cinema_id, $sku->id, 1000, 'receipt', 'qa-counter-stock-1', $staff->id, 'Nhập một ly');

        $this->postCounterFood(['sale_token' => (string) Str::uuid(),
            'items' => [$drink->id => 2]])->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(1000, \App\Models\CinemaStock::sole()->quantity_milli);

        $this->postCounterFood(['sale_token' => (string) Str::uuid(),
            'items' => [$drink->id => 1]])->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, \App\Models\CinemaStock::sole()->quantity_milli);
        $this->assertSame(1000, FoodOrder::sole()->items()->firstOrFail()->recipe_snapshot[0]['total_milli']);
        $this->assertSame('5000.25', FoodOrder::sole()->items()->firstOrFail()->unit_cost_price);
    }
    public function test_standalone_food_sale_preserves_fractional_prices_and_exact_change(): void
    {
        $this->actingAs($this->staff());
        $drink = FoodItem::create(['name' => 'Nước giá lẻ', 'price' => '0.10', 'status' => 'available']);
        $popcorn = FoodItem::create(['name' => 'Bắp giá lẻ', 'price' => '0.20', 'status' => 'available']);

        $this->postCounterFood([
            'items' => [$drink->id => 3, $popcorn->id => 2],
            'cash_received' => 1, 'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();

        $sale = Order::firstOrFail();
        $this->assertSame('0.70', $sale->total_amount);
        $this->assertSame('0.30', $sale->cash_change);
        $this->assertSame(70, MoneyAmount::toCents((string) $sale->payments()->firstOrFail()->amount));
        $this->assertSame(70, MoneyAmount::toCents((string) $sale->foodOrders()->firstOrFail()->total_price));
        $this->assertDatabaseHas('food_order_items', ['food_item_id' => $drink->id, 'quantity' => 3, 'price' => '0.10']);
    }

    public function test_counter_ticket_bank_transfer_uses_final_qr_amount_and_keeps_cash_drawer_unchanged(): void
    {
        [$show, $seats] = $this->show();
        $staff = $this->staff();
        $this->actingAs($staff);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);
        $this->openTestShift($staff->cinema_id);
        $token = (string) Str::uuid();
        $form = [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id], 'sale_token' => $token,
            'payment_method' => 'bank_transfer', 'transfer_amount' => 70000,
            'transfer_confirmed' => '1', 'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ];

        $this->get(route('admin.tickets.create', ['showtime_id' => $show->id]))->assertOk()
            ->assertSee('Ngân hàng')->assertSee('113366668888')
            ->assertSee('img.vietqr.io/image/970415-113366668888');
        $this->postCounterTicket(array_replace($form, ['transfer_amount' => 69999]))->assertSessionHasErrors('transfer_amount');
        $this->postCounterTicket(array_diff_key($form, ['transfer_confirmed' => true]))->assertSessionHasErrors('transfer_confirmed');
        $this->assertDatabaseCount('orders', 0);

        $this->postCounterTicket($form)->assertRedirect();
        $order = Order::firstOrFail();
        $this->assertNull($order->cash_received);
        $this->assertNull($order->cash_change);
        $this->assertEquals(70000, $order->total_amount);
        $this->assertSame('bank_transfer', Payment::firstOrFail()->method);
        $this->assertEquals(0, CashierShift::firstOrFail()->expectedCash());
        $this->postCounterTicket($form)->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_counter_ticket_rejects_transfer_if_method_is_not_configured_or_enabled(): void
    {
        [$show, $seats] = $this->show();
        $this->actingAs($this->staff());
        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'bank_transfer',
            'transfer_amount' => 70000, 'transfer_confirmed' => '1', 'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ])->assertSessionHasErrors('payment_method');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_transfer_rounds_fractional_unit_prices_to_the_exact_qr_amount(): void
    {
        [$show, $seats] = $this->show();
        $show->update(['base_price' => 70000.50]);
        $combo = FoodItem::create(['name' => 'Combo giá lẻ', 'price' => 5000.50, 'status' => 'available']);
        $staff = $this->staff();
        $this->actingAs($staff);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);

        $this->get(route('admin.tickets.create', ['showtime_id' => $show->id]))->assertOk()
            ->assertSee('data-price="70001"', false)
            ->assertSee('data-price="5001"', false);

        $form = [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'items' => [$combo->id => 1], 'sale_token' => (string) Str::uuid(),
            'payment_method' => 'bank_transfer', 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ];
        $this->postCounterTicket($form + ['transfer_amount' => 75001])->assertSessionHasErrors('transfer_amount');
        $this->assertDatabaseCount('orders', 0);
        $this->postCounterTicket($form + ['transfer_amount' => 75002])->assertRedirect();
        $this->assertEquals(75002, Order::firstOrFail()->total_amount);
        $this->assertEquals(75002, Payment::sum('amount'));
        $this->assertEquals(5001, FoodOrder::firstOrFail()->total_price);
    }

    public function test_transfer_rechecks_discounted_ticket_and_combo_total_before_issuing_tickets(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name' => 'Combo chuyển khoản', 'price' => 59000, 'status' => 'available']);
        $member = User::factory()->create(['role' => 'customer']);
        $promo = $this->promotion(['type' => 'percent', 'value' => 20]);
        $staff = $this->staff();
        $this->actingAs($staff);
        PaymentMethod::where('code', 'bank_transfer')->firstOrFail()->update([
            'bank_bin' => '970415', 'bank_account' => '113366668888',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);
        $form = [
            'showtime_id' => $show->id, 'seat_ids' => $seats->pluck('id')->all(),
            'items' => [$combo->id => 1], 'customer_type' => 'member', 'user_id' => $member->id,
            'promo_code' => $promo->code, 'payment_method' => 'bank_transfer',
            'transfer_confirmed' => '1', 'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888', 'sale_token' => (string) Str::uuid(),
        ];
        $this->postCounterTicket($form + ['transfer_amount' => 209000])->assertSessionHasErrors('transfer_amount');
        $this->assertDatabaseCount('tickets', 0);
        $this->postCounterTicket($form + ['transfer_amount' => 167200])->assertRedirect();
        $this->assertEquals(167200, Order::firstOrFail()->total_amount);
        $this->assertEquals(167200, Payment::sum('amount'));
        $this->assertSame(3, Payment::where('method', 'bank_transfer')->count());
    }

    public function test_transfer_rejects_a_qr_for_a_bank_account_that_was_changed_during_sale(): void
    {
        [$show, $seats] = $this->show();
        $this->actingAs($this->staff());
        $method = PaymentMethod::where('code', 'bank_transfer')->firstOrFail();
        $method->update([
            'bank_bin' => '970415', 'bank_account' => '222222222222',
            'bank_account_name' => 'TD CINEMA', 'is_enabled' => true,
        ]);

        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'bank_transfer',
            'transfer_amount' => 70000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ])->assertSessionHasErrors('transfer_bank_account');
        $this->assertDatabaseCount('orders', 0);

        $method->update(['bank_account' => '113366668888', 'bank_bin' => '970436']);
        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'bank_transfer',
            'transfer_amount' => 70000, 'transfer_confirmed' => '1',
            'transfer_bank_bin' => '970415', 'transfer_bank_account' => '113366668888',
        ])->assertSessionHasErrors('transfer_bank_bin');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_guest_and_member_counter_sales_are_idempotent_and_use_server_prices(): void
    {
        [$show,$seats] = $this->show();
        $staff = $this->staff();
        $this->actingAs($staff);
        $token = (string) Str::uuid();
        $form = ['showtime_id'=>$show->id,'seat_ids'=>$seats->pluck('id')->all(),'sale_token'=>$token,'price'=>1];
        $this->postCounterTicket($form)->assertRedirect();
        $this->postCounterTicket($form)->assertRedirect();
        $this->assertDatabaseCount('tickets',2);
        $this->assertEquals(150000,Payment::sum('amount'));
        $this->assertTrue(Ticket::whereNull('user_id')->where('sold_by',$staff->id)->where('sales_channel','counter')->count() === 2);
        $this->assertDatabaseCount('orders', 1);
        $sale = Order::firstOrFail();
        $this->assertSame($sale->id, Ticket::first()->order_id);
        $this->assertSame($sale->qr_token, Ticket::first()->qr_code);
        $this->assertMatchesRegularExpression('/^TD-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $sale->public_code);
        $this->get(route('admin.tickets.index', ['q' => $sale->public_code]))
            ->assertOk()->assertViewHas('tickets', fn ($rows) => $rows->contains('id', Ticket::first()->id));
        $this->get(route('admin.tickets.index', ['q' => strtolower(str_replace('-', '', $sale->public_code))]))
            ->assertOk()->assertViewHas('tickets', fn ($rows) => $rows->contains('id', Ticket::first()->id));
        $this->get(route('admin.tickets.index', ['q' => $sale->qr_token]))
            ->assertOk()->assertViewHas('tickets', fn ($rows) => $rows->contains('id', Ticket::first()->id));
        $this->assertGreaterThanOrEqual(35, strlen($sale->qr_token));
        $this->assertSame(1, Ticket::where('showtime_id', $show->id)->distinct()->count('qr_code'));
        $this->postCounterTicket($form + ['seat_id'=>$seats[0]->id])->assertRedirect();
        $customer = User::factory()->create(['role'=>'customer']);
        [$otherShow,$otherSeats] = $this->show();
        CashierShift::where('cashier_id', $staff->id)->where('active_claim', 1)->firstOrFail()->update(['closed_at' => now()]);
        $staff->update(['cinema_id' => $otherShow->room->cinema_id]);
        $this->postCounterTicket(['showtime_id'=>$otherShow->id,'seat_ids'=>[$otherSeats[0]->id], 'user_id'=>$customer->id,'sale_token'=>(string)Str::uuid()])->assertRedirect();
        $this->assertDatabaseHas('tickets',['user_id'=>$customer->id,'sold_by'=>$staff->id,'showtime_id'=>$otherShow->id]);
    }

    public function test_counter_rejects_invalid_showtime_and_held_or_sold_seat(): void
    {
        [$show,$seats] = $this->show();
        $this->actingAs($this->staff());
        $form = ['showtime_id'=>$show->id,'seat_ids'=>[$seats[0]->id],'sale_token'=>(string)Str::uuid()];
        $this->postCounterTicket($form)->assertRedirect();
        $this->postCounterTicket(array_replace($form,['sale_token'=>(string)Str::uuid()]))->assertSessionHasErrors('seat_ids');
        $show->update(['status'=>'cancelled']);
        $this->postCounterTicket(array_replace($form,['seat_ids'=>[$seats[1]->id],'sale_token'=>(string)Str::uuid()]))->assertSessionHasErrors('showtime_id');
    }

    public function test_counter_ticket_limits_match_online_seats_and_combo_quantity(): void
    {
        [$show, $seats] = $this->show();
        $show->room->update(['total_seats' => 9]);
        foreach (range(3, 9) as $number) {
            $seats->push(Seat::create([
                'room_id' => $show->room_id, 'seat_row' => 'A', 'seat_number' => $number,
                'seat_type' => 'normal', 'extra_price' => 0, 'status' => 1,
            ]));
        }
        $combo = FoodItem::create(['name' => 'Combo giới hạn', 'price' => 59000, 'status' => 'available']);
        $this->actingAs($this->staff());

        $this->get(route('admin.tickets.create', ['showtime_id' => $show->id]))
            ->assertOk()->assertSee('data-max-seats="8"', false)->assertSee('max="10"', false);
        $this->postCounterTicket( [
            'showtime_id' => $show->id, 'seat_ids' => $seats->pluck('id')->all(),
            'items' => [$combo->id => 1], 'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('seat_ids');
        $this->postCounterTicket( [
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'items' => [$combo->id => 11], 'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('items.'.$combo->id);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('food_orders', 0);

        $this->postCounterTicket( [
            'showtime_id' => $show->id, 'seat_ids' => $seats->take(8)->pluck('id')->all(),
            'items' => [$combo->id => 10], 'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();
        $this->assertDatabaseCount('tickets', 8);
        $this->assertDatabaseHas('food_order_items', ['food_item_id' => $combo->id, 'quantity' => 10]);
    }

    public function test_standalone_food_quantity_uses_online_combo_limit(): void
    {
        $combo = FoodItem::create(['name' => 'Combo giới hạn', 'price' => 59000, 'status' => 'available']);
        $this->actingAs($this->staff());
        $this->get(route('admin.food-orders.create'))->assertOk()->assertSee('max="10"', false);

        $this->postCounterFood( [
            'sale_token' => (string) Str::uuid(), 'items' => [$combo->id => 11],
        ])->assertSessionHasErrors('items.'.$combo->id);
        $this->assertDatabaseCount('food_orders', 0);

        $this->postCounterFood( [
            'sale_token' => (string) Str::uuid(), 'items' => [$combo->id => 10],
        ])->assertRedirect();
        $this->assertDatabaseHas('food_order_items', ['food_item_id' => $combo->id, 'quantity' => 10]);
    }

    public function test_counter_can_sell_optional_combo_with_tickets_once_and_use_server_prices(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name'=>'Combo bắp nước','price'=>59000,'status'=>'available']);
        $staff = $this->staff();
        $this->actingAs($staff);
        $form = [
            'showtime_id'=>$show->id, 'seat_ids'=>$seats->pluck('id')->all(),
            'customer_type'=>'guest', 'items'=>[$combo->id=>2],
            'sale_token'=>(string) Str::uuid(), 'total_price'=>1,
        ];
        $this->postCounterTicket( $form)->assertRedirect();
        $this->postCounterTicket( $form)->assertRedirect();

        $this->assertDatabaseCount('tickets', 2);
        $this->assertDatabaseCount('food_orders', 1);
        $order = FoodOrder::firstOrFail();
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(Ticket::first()->order_id, $order->order_id);
        $this->assertSame(Ticket::first()->qr_code, $order->pickup_code);
        $this->assertNotNull($order->order->public_code);
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'q' => $order->order->public_code]))
            ->assertOk()->assertViewHas('orders', fn ($rows) => $rows->contains('id', $order->id));
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'q' => strtolower(str_replace('-', '', $order->order->public_code))]))
            ->assertOk()->assertViewHas('orders', fn ($rows) => $rows->contains('id', $order->id));
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'q' => $order->pickup_code]))
            ->assertOk()->assertViewHas('orders', fn ($rows) => $rows->contains('id', $order->id));
        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('MÃ NHẬN BẮP NƯỚC')->assertSee($order->order->public_code);
        $this->assertSame(Ticket::first()->id, $order->ticket_id);
        $this->assertSame($staff->id, $order->sold_by);
        $this->assertDatabaseHas('food_order_items', ['food_order_id'=>$order->id, 'food_item_id'=>$combo->id, 'quantity'=>2, 'price'=>59000]);
        $this->assertEquals(118000, $order->payment->amount);
        $this->assertEquals(268000, Invoice::first()->total_amount);
        $report = app(RevenueReportService::class)->build(['from'=>now()->toDateString(),'to'=>now()->toDateString(),'movie_id'=>null,'cinema_id'=>null]);
        $reportCode = app(RevenueReportService::class)->details(['from'=>now()->toDateString(),'to'=>now()->toDateString(),'movie_id'=>null,'cinema_id'=>null])->first()->qr_code;
        $this->assertSame($order->receiptCode(), $reportCode);
        $this->assertEquals(150000, $report['summary']['revenue']);
        $this->assertEquals(118000, $report['summary']['food_revenue']);
        $this->assertEquals(268000, $report['summary']['total_revenue']);
        $this->get(route('admin.tickets.show', Ticket::first()))
            ->assertOk()
            ->assertSee('Combo bắp nước')
            ->assertSee('268.000')
            ->assertSeeInOrder(['ticket-detail__topbar', 'Quay về Quản lý vé', 'ticket-detail__header'], false)
            ->assertSee('Check-in toàn bộ 2 ghế còn lại')
            ->assertDontSee('ticket-booking-title');
    }

    public function test_counter_rejects_unavailable_combo_without_creating_tickets(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name'=>'Combo hết hàng','price'=>59000,'status'=>'unavailable']);
        $this->actingAs($this->staff());
        $this->postCounterTicket( [
            'showtime_id'=>$show->id, 'seat_ids'=>[$seats[0]->id],
            'items'=>[$combo->id=>1], 'sale_token'=>(string) Str::uuid(),
        ])->assertSessionHasErrors('items');
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('food_orders', 0);
    }

    public function test_member_counter_sale_applies_existing_discount_and_awards_stars_once(): void
    {
        [$show,$seats] = $this->show();
        $member = User::factory()->create(['role'=>'customer']);
        $member->forceFill(['points'=>3000])->save();
        $this->actingAs($this->staff());
        $form = ['showtime_id'=>$show->id,'seat_ids'=>[$seats[0]->id],'user_id'=>$member->id,'sale_token'=>(string)Str::uuid()];
        $this->postCounterTicket($form)->assertRedirect();
        $this->postCounterTicket($form)->assertRedirect();
        $this->assertEquals(63000,Ticket::first()->price);
        $this->assertEquals(63000,Payment::first()->amount);
        $this->assertEquals(3063,$member->fresh()->points);
    }

    public function test_member_promotion_list_only_contains_available_and_eligible_codes(): void
    {
        [$show, $seats] = $this->show();
        $member = User::factory()->create(['role'=>'customer']);
        $member->forceFill(['points'=>3000])->save();
        $general = $this->promotion(['code'=>'GENERAL']);
        $gift = $this->promotion(['code'=>'MEMBERGIFT', 'is_member_gift'=>true, 'min_member_points'=>1000]);
        $locked = $this->promotion(['code'=>'LOCKEDGIFT', 'is_member_gift'=>true, 'min_member_points'=>5000]);
        $expired = $this->promotion(['code'=>'EXPIRED', 'end_date'=>today()->subDay()]);
        $exhausted = $this->promotion(['code'=>'EXHAUSTED', 'usage_limit'=>0]);
        $future = $this->promotion(['code'=>'FUTURE', 'start_date'=>today()->addDay()]);
        $this->actingAs($this->staff());

        $url = route('admin.tickets.member-promotions', ['user_id'=>$member->id]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'promotions')
            ->assertJsonFragment(['code'=>$general->code])->assertJsonFragment(['code'=>$gift->code])
            ->assertJsonMissing(['code'=>$locked->code])->assertJsonMissing(['code'=>$expired->code])
            ->assertJsonMissing(['code'=>$exhausted->code])->assertJsonMissing(['code'=>$future->code])
            ->assertJsonPath('membership.discount_percent', 10);

        foreach ([$general, $gift] as $promotion) $promotion->update(['status'=>'expired']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'promotions');
        $this->get(route('admin.tickets.create', ['showtime_id'=>$show->id]))
            ->assertOk()->assertSee('Không có khuyến mãi nào khả dụng.');
        $this->actingAs(User::factory()->create(['role'=>'customer']))->getJson($url)->assertForbidden();
    }

    public function test_counter_promotion_replaces_member_discount_and_discounts_tickets_and_combo_once(): void
    {
        [$show, $seats] = $this->show();
        $combo = FoodItem::create(['name'=>'Combo thử', 'price'=>50000, 'status'=>'available']);
        $member = User::factory()->create(['role'=>'customer']);
        $member->forceFill(['points'=>3000])->save();
        $promotion = $this->promotion(['code'=>'SAVE20', 'usage_limit'=>1]);
        $this->actingAs($this->staff());
        $form = ['showtime_id'=>$show->id, 'seat_ids'=>$seats->pluck('id')->all(),
            'customer_type'=>'member', 'user_id'=>$member->id, 'promo_code'=>$promotion->code,
            'items'=>[$combo->id=>1], 'sale_token'=>(string) Str::uuid(), 'total_price'=>1];

        $this->postCounterTicket( $form)->assertRedirect();
        $this->postCounterTicket( $form)->assertRedirect();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertEquals(160000, Invoice::first()->total_amount);
        $this->assertSame($promotion->id, Invoice::first()->promotion_id);
        $this->assertEquals(0, Invoice::first()->membership_discount);
        $this->assertEquals(120000, Ticket::sum('price'));
        $this->assertEquals(40000, FoodOrder::first()->total_price);
        $this->assertEquals(160000, Payment::sum('amount'));
        $this->assertSame(0, $promotion->fresh()->usage_limit);
        $this->assertSame(3160, $member->fresh()->points);
        $this->get(route('admin.tickets.show', Ticket::first()))->assertOk()->assertSee('SAVE20');
    }

    public function test_counter_rejects_member_promotion_that_is_ineligible_or_exhausted(): void
    {
        [$show, $seats] = $this->show();
        $member = User::factory()->create(['role'=>'customer']);
        $promotion = $this->promotion(['code'=>'POINTS100', 'is_member_gift'=>true, 'min_member_points'=>100]);
        $this->actingAs($this->staff());
        $form = ['showtime_id'=>$show->id, 'seat_ids'=>[$seats[0]->id],
            'customer_type'=>'member', 'user_id'=>$member->id, 'promo_code'=>$promotion->code,
            'sale_token'=>(string) Str::uuid()];
        $this->postCounterTicket( $form)->assertSessionHasErrors('promo_code');
        $member->forceFill(['points'=>100])->save();
        $promotion->update(['usage_limit'=>0]);
        $this->postCounterTicket( $form)->assertSessionHasErrors('promo_code');
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_counter_respects_online_hold_and_preserves_published_showtime_with_tickets(): void
    {
        [$show,$seats] = $this->show();
        $staff = $this->staff();
        $this->actingAs($staff);
        Cache::put('booking-hold:'.$show->id.':A1', ['token'=>'other', 'expires_at'=>now()->addMinutes(5)->timestamp], now()->addMinutes(5));
        $this->postCounterTicket( ['showtime_id'=>$show->id,'seat_ids'=>[$seats[0]->id],'sale_token'=>(string)Str::uuid()])->assertSessionHasErrors('seat_ids');
        Cache::forget('booking-hold:'.$show->id.':A1');
        $this->postCounterTicket( ['showtime_id'=>$show->id,'seat_ids'=>[$seats[0]->id],'sale_token'=>(string)Str::uuid()])->assertRedirect();
        $this->actingAs(User::factory()->create(['role'=>'admin']))->put(route('admin.showtimes.update', $show), [
            'movie_id'=>$show->movie_id,'room_id'=>$show->room_id,'start_time'=>$show->start_time->format('Y-m-d\TH:i'),
            'end_time'=>$show->end_time->format('Y-m-d\TH:i'),'base_price'=>90000,'status'=>'active',
        ])->assertSessionHasErrors('showtime');
        $this->assertEquals(70000,$show->fresh()->base_price);
    }

    public function test_online_and_counter_cannot_claim_each_others_sold_or_held_seats(): void
    {
        [$show, $seats] = $this->show();
        $staff = $this->staff();
        $this->actingAs($staff);
        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();

        $customer = User::factory()->create(['role' => 'customer', 'email_verified_at' => now()]);
        $this->actingAs($customer);
        $this->postJson(route('booking.hold', $show), ['seats' => ['A1']])->assertUnprocessable();
        $this->postJson(route('booking.hold', $show), ['seats' => ['A2']])->assertOk();
        $this->assertNotNull(Cache::get("booking-hold:{$show->id}:A2"));

        // Simulate the cashier's separate browser session while preserving the customer's cache hold.
        session()->forget(['booking.hold', 'booking.seats', 'booking.showtime_id']);
        $this->actingAs($staff);
        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[1]->id],
            'sale_token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('seat_ids');
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_standalone_food_sale_is_paid_once_and_fulfilled_once(): void
    {
        $water = FoodItem::create(['name'=>'Nước suối','price'=>12000,'status'=>'available']);
        $popcorn = FoodItem::create(['name'=>'Bắp','price'=>35000,'status'=>'available']);
        $staff = $this->staff();
        $this->actingAs($staff);
        $form = ['sale_token'=>(string)Str::uuid(),'items'=>[$water->id=>2,$popcorn->id=>1],'total_price'=>1];
        $this->postCounterFood($form)->assertRedirect();
        $this->postCounterFood($form)->assertRedirect();
        $order = FoodOrder::firstOrFail();
        $this->assertDatabaseCount('food_orders',1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(Order::first()->id, $order->order_id);
        $this->assertSame(Order::first()->qr_token, $order->pickup_code);
        $this->assertNull($order->ticket_id);
        $this->assertNull($order->user_id);
        $this->assertEquals(59000,$order->total_price);
        $this->assertEquals(59000,$order->payment->amount);
        $this->assertSame(2,$order->items()->count());
        $report = app(RevenueReportService::class)->build(['from'=>now()->toDateString(),'to'=>now()->toDateString(),'movie_id'=>null,'cinema_id'=>null]);
        $this->assertEquals(59000,$report['summary']['food_revenue']);
        $this->assertEquals(59000,$report['summary']['total_revenue']);
        $this->assertEquals(0,$report['summary']['revenue']);
        $this->post(route('admin.food-orders.fulfill',$order))->assertSessionHas('success');
        $this->post(route('admin.food-orders.fulfill',$order))->assertSessionHas('error');
        $this->assertNotNull($order->fresh()->fulfilled_at);
        $popcorn->update(['status'=>'unavailable']);
        $this->postCounterFood(['sale_token'=>(string)Str::uuid(),'items'=>[$popcorn->id=>1]])->assertSessionHasErrors('items');
    }

    public function test_food_management_combines_all_channels_and_checkin_is_separate_from_ticket(): void
    {
        [$show, $seats] = $this->show();
        $staff = $this->staff();
        $customer = User::factory()->create(['role' => 'customer']);
        $product = FoodItem::create(['name' => 'Bắp thử', 'price' => 35000, 'status' => 'available']);
        $ticket = Ticket::create([
            'user_id' => $customer->id, 'showtime_id' => $show->id, 'seat_id' => $seats[0]->id,
            'price' => 70000, 'status' => 'confirmed', 'booked_at' => now(),
        ]);
        Payment::create(['ticket_id' => $ticket->id, 'amount' => 105000, 'method' => 'momo', 'status' => 'paid', 'paid_at' => now()]);
        $online = FoodOrder::create([
            'user_id' => $customer->id, 'ticket_id' => $ticket->id,
            'total_price' => 35000, 'pickup_code' => 'FONLINE', 'status' => 'completed',
        ]);
        $online->items()->create(['food_item_id' => $product->id, 'quantity' => 1, 'price' => 35000]);

        $counterTicket = Ticket::create([
            'user_id' => null, 'sold_by' => $staff->id, 'sales_channel' => 'counter',
            'showtime_id' => $show->id, 'seat_id' => $seats[1]->id,
            'price' => 80000, 'status' => 'confirmed', 'booked_at' => now(),
        ]);
        $counterWithTicket = FoodOrder::create([
            'user_id' => null, 'sold_by' => $staff->id, 'ticket_id' => $counterTicket->id,
            'total_price' => 35000, 'pickup_code' => 'FWITH', 'status' => 'completed',
        ]);
        Payment::create(['food_order_id' => $counterWithTicket->id, 'amount' => 35000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $standalone = FoodOrder::create([
            'user_id' => null, 'sold_by' => $staff->id,
            'total_price' => 35000, 'pickup_code' => 'FONLY', 'status' => 'completed',
        ]);
        Payment::create(['food_order_id' => $standalone->id, 'amount' => 35000, 'method' => 'cash', 'status' => 'paid', 'paid_at' => now()]);
        $unpaid = FoodOrder::create([
            'user_id' => null, 'sold_by' => $staff->id,
            'total_price' => 35000, 'pickup_code' => 'FUNPAID', 'status' => 'completed',
        ]);

        $this->actingAs($staff);
        $this->get(route('admin.food-orders.index'))->assertOk()
            ->assertSee('FONLINE')->assertSee('FWITH')->assertSee('FONLY')->assertDontSee('FUNPAID');
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'channel' => 'online']))
            ->assertOk()->assertSee('FONLINE')->assertDontSee('FWITH')->assertDontSee('FONLY');
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'channel' => 'counter_ticket']))
            ->assertOk()->assertSee('FWITH')->assertDontSee('FONLINE')->assertDontSee('FONLY');
        $this->get(route('admin.food-orders.index', ['view' => 'all', 'q' => 'FONLY']))
            ->assertOk()->assertSee('FONLY')->assertDontSee('FONLINE');
        $this->get(route('admin.food-orders.show', $online))->assertOk()
            ->assertSee('Bắp thử')->assertSee('Xác nhận đã giao 1 phần còn lại')
            ->assertSee('alt="QR nhận bắp nước FONLINE"', false)
            ->assertSee('data:image/svg+xml;base64,', false);

        $this->post(route('admin.food-orders.fulfill', $unpaid))->assertSessionHas('error');
        $this->post(route('admin.food-orders.items.fulfill', [$online, $online->items()->firstOrFail()]), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->post(route('admin.food-orders.fulfill', $online))->assertSessionHas('error');
        $this->assertNotNull($online->fresh()->fulfilled_at);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->get(route('admin.food-orders.index', ['view' => 'history']))
            ->assertOk()->assertSee('FONLINE')->assertDontSee('FWITH');
    }

    public function test_food_combos_can_be_checked_in_separately_then_all_remaining_in_one_order(): void
    {
        $popcorn = FoodItem::create(['name' => 'Combo bắp', 'price' => 35000, 'status' => 'available']);
        $drink = FoodItem::create(['name' => 'Combo nước', 'price' => 22000, 'status' => 'available']);
        $this->actingAs($this->staff());
        $this->postCounterFood( [
            'sale_token' => (string) Str::uuid(),
            'items' => [$popcorn->id => 2, $drink->id => 1],
        ])->assertRedirect();
        $order = FoodOrder::with('items')->firstOrFail();
        $popcornLine = $order->items->firstWhere('food_item_id', $popcorn->id);
        $drinkLine = $order->items->firstWhere('food_item_id', $drink->id);

        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('Đã giao 0/2')->assertSee('Xác nhận đã giao 3 phần còn lại');
        $this->post(route('admin.food-orders.items.fulfill', [$order, $popcornLine]), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->assertSame(1, $popcornLine->fresh()->fulfilled_quantity);
        $this->assertNull($order->fresh()->fulfilled_at);
        $this->get(route('admin.food-orders.index'))->assertOk()->assertSee('Đã giao 1/3 phần');

        $this->post(route('admin.food-orders.items.fulfill', [$order, $popcornLine]), ['quantity' => 2])
            ->assertSessionHas('error');
        $this->assertSame(1, $popcornLine->fresh()->fulfilled_quantity);
        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('success');
        $this->assertSame(2, $popcornLine->fresh()->fulfilled_quantity);
        $this->assertSame(1, $drinkLine->fresh()->fulfilled_quantity);
        $this->assertNotNull($popcornLine->fresh()->fulfilled_at);
        $this->assertNotNull($order->fresh()->fulfilled_at);
        $this->post(route('admin.food-orders.items.fulfill', [$order, $drinkLine]), ['quantity' => 1])
            ->assertSessionHas('error');
        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('error');
    }

    public function test_combo_components_are_snapshotted_and_can_be_delivered_in_separate_batches(): void
    {
        $combo = FoodItem::create(['name' => 'Combo hai nước', 'price' => 60000, 'status' => 'available',
            'components' => [['name' => 'Bắp lớn', 'quantity' => 1], ['name' => 'Nước ngọt', 'quantity' => 2]]]);
        $this->actingAs($this->staff());
        $this->postCounterFood(['sale_token' => (string) Str::uuid(), 'items' => [$combo->id => 2]])->assertRedirect();
        $order = FoodOrder::with('items')->firstOrFail();
        $line = $order->items->firstOrFail();
        $this->assertSame('Combo hai nước', $line->product_name);
        $this->assertSame('Bắp lớn', $line->components_snapshot[0]['name']);
        $combo->update(['name' => 'Combo đã đổi', 'components' => [['name' => 'Bắp nhỏ', 'quantity' => 1]]]);
        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('Bắp lớn')->assertSee('Nước ngọt');
        $this->get(route('admin.food-orders.index', ['q' => 'Combo hai nước', 'view' => 'all']))
            ->assertOk()->assertSee('Mã nhận đồ · '.$order->receiptCode());

        $this->post(route('admin.food-orders.items.components.fulfill', [$order, $line, 0]), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->assertSame(0, $line->fresh()->fulfilled_quantity);
        $this->get(route('admin.food-orders.index'))->assertOk()->assertSee('Đang giao thành phần');
        $this->get(route('admin.food-orders.show', $order))->assertOk()->assertSee('Đang giao thành phần');
        $this->post(route('admin.food-orders.items.components.fulfill', [$order, $line, 1]), ['quantity' => 2])
            ->assertSessionHas('success');
        $this->assertSame(1, $line->fresh()->fulfilled_quantity);
        $this->assertNull($order->fresh()->fulfilled_at);
        $this->post(route('admin.food-orders.items.components.fulfill', [$order, $line, 1]), ['quantity' => 3])
            ->assertSessionHas('error');
        $this->assertSame(2, $line->fresh()->components_snapshot[1]['fulfilled']);

        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('success');
        $this->assertSame(2, $line->fresh()->fulfilled_quantity);
        $this->assertNotNull($order->fresh()->fulfilled_at);
        $this->assertDatabaseHas('food_fulfillments', ['food_order_item_id' => $line->id,
            'component_name' => 'Bắp lớn', 'quantity' => 1, 'mode' => 'selected']);
        $this->assertDatabaseCount('food_fulfillments', 4);
    }

    public function test_legacy_food_line_discloses_that_catalog_name_and_components_are_not_sale_snapshots(): void
    {
        $combo = FoodItem::create(['name' => 'Combo ban đầu', 'price' => 60000, 'status' => 'available',
            'components' => [['name' => 'Bắp', 'quantity' => 1], ['name' => 'Nước', 'quantity' => 1]]]);
        $this->actingAs($this->staff());
        $this->postCounterFood(['sale_token' => (string) Str::uuid(), 'items' => [$combo->id => 1]])->assertRedirect();
        $order = FoodOrder::with('items')->firstOrFail();
        $order->items->firstOrFail()->update(['product_name' => null, 'components_snapshot' => null]);
        $combo->update(['name' => 'Combo menu mới']);

        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('Combo menu mới · tên menu hiện tại của đơn cũ')
            ->assertSee('Đơn cũ không lưu thành phần tại lúc bán');
        $this->get(route('admin.food-orders.index', ['view' => 'all']))->assertOk()
            ->assertSee('Combo menu mới · tên menu hiện tại của đơn cũ');
        $payment = Payment::where('food_order_id', $order->id)->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.payments.show', $payment))->assertOk()
            ->assertSee('Combo menu mới · tên menu hiện tại của đơn cũ');
    }

    public function test_each_partial_and_remaining_food_delivery_records_quantity_actor_and_time(): void
    {
        $popcorn = FoodItem::create(['name' => 'Bắp thử', 'price' => 35000, 'status' => 'available']);
        $drink = FoodItem::create(['name' => 'Nước thử', 'price' => 22000, 'status' => 'available']);
        $staff = $this->staff();
        $this->actingAs($staff)->postCounterFood([
            'sale_token' => (string) Str::uuid(), 'items' => [$popcorn->id => 2, $drink->id => 1],
        ])->assertRedirect();
        $order = FoodOrder::with('items')->firstOrFail();
        $popcornLine = $order->items->firstWhere('food_item_id', $popcorn->id);
        $drinkLine = $order->items->firstWhere('food_item_id', $drink->id);

        $this->post(route('admin.food-orders.items.fulfill', [$order, $popcornLine]), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('food_fulfillments', [
            'food_order_id' => $order->id, 'food_order_item_id' => $popcornLine->id,
            'fulfilled_by' => $staff->id, 'quantity' => 1, 'mode' => 'selected',
        ]);
        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('success');
        $this->assertDatabaseHas('food_fulfillments', [
            'food_order_item_id' => $popcornLine->id, 'quantity' => 1, 'mode' => 'all',
        ]);
        $this->assertDatabaseHas('food_fulfillments', [
            'food_order_item_id' => $drinkLine->id, 'quantity' => 1, 'mode' => 'all',
        ]);
        $this->assertDatabaseCount('food_fulfillments', 3);
        $this->assertNotNull(\DB::table('food_fulfillments')->first()->fulfilled_at);
        $this->get(route('admin.food-orders.show', $order))->assertOk()
            ->assertSee('Các lần đã giao')->assertSee($staff->name);
        $this->post(route('admin.food-orders.fulfill', $order))->assertSessionHas('error');
        $this->assertDatabaseCount('food_fulfillments', 3);
    }

    public function test_last_individual_combo_checkin_completes_order_and_rejects_other_orders_item(): void
    {
        $item = FoodItem::create(['name' => 'Combo thử', 'price' => 30000, 'status' => 'available']);
        $this->actingAs($this->staff());
        foreach (range(1, 2) as $number) {
            $this->postCounterFood( [
                'sale_token' => (string) Str::uuid(), 'items' => [$item->id => 1],
            ])->assertRedirect();
        }
        [$first, $second] = FoodOrder::with('items')->orderBy('id')->get()->all();
        $this->post(route('admin.food-orders.items.fulfill', [$first, $second->items->first()]), ['quantity' => 1])
            ->assertNotFound();
        $this->assertNull($first->fresh()->fulfilled_at);
        $this->post(route('admin.food-orders.items.fulfill', [$first, $first->items->first()]), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->assertNotNull($first->fresh()->fulfilled_at);
        $this->assertNull($second->fresh()->fulfilled_at);
    }

    public function test_food_sale_requires_permission(): void
    {
        $item = FoodItem::create(['name'=>'Nước','price'=>10000,'status'=>'available']);
        $order = FoodOrder::create(['user_id' => null, 'total_price' => 10000, 'pickup_code' => 'FNOACCESS', 'status' => 'completed']);
        $orderItem = $order->items()->create(['food_item_id' => $item->id, 'quantity' => 1, 'price' => 10000]);
        $this->actingAs(User::factory()->create(['role'=>'customer']))->get(route('admin.food-orders.index'))->assertForbidden();
        $this->get(route('admin.food-orders.show', $order))->assertForbidden();
        $this->post(route('admin.food-orders.fulfill', $order))->assertForbidden();
        $this->post(route('admin.food-orders.items.fulfill', [$order, $orderItem]), ['quantity' => 1])->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'customer']))->post(route('admin.food-orders.store'),['sale_token'=>(string)Str::uuid(),'items'=>[$item->id=>1]])->assertForbidden();
        $this->assertDatabaseCount('food_orders',1);
    }

    public function test_single_drink_popcorn_and_combo_can_each_be_sold_without_a_ticket(): void
    {
        $this->actingAs($this->staff());
        foreach (['Nước suối'=>12000,'Bắp rang'=>35000,'Combo bắp nước'=>59000] as $name=>$price) {
            $product = FoodItem::create(['name'=>$name,'price'=>$price,'status'=>'available']);
            $this->postCounterFood(['sale_token'=>(string)Str::uuid(),'items'=>[$product->id=>1]])->assertRedirect();
            $this->assertDatabaseHas('food_order_items',['food_item_id'=>$product->id,'quantity'=>1,'price'=>$price]);
        }
        $this->assertSame(3,FoodOrder::whereNull('ticket_id')->count());
        PaymentMethod::where('code','cash')->update(['is_enabled'=>false]);
        $this->postCounterFood(['sale_token'=>(string)Str::uuid(),'items'=>[$product->id=>1]])->assertSessionHas('error');
        $this->assertDatabaseCount('food_orders',3);
    }

    public function test_staff_can_open_counter_pages_and_receipt(): void
    {
        [$show] = $this->show();
        FoodItem::create(['name'=>'Nước suối','price'=>12000,'status'=>'available']);
        $this->actingAs($this->staff());
        $this->get(route('admin.tickets.create', ['showtime_id'=>$show->id]))
            ->assertOk()->assertSee('Bán vé tại quầy')->assertSee('1. Khách vãng lai')
            ->assertSee('2. Thành viên')->assertSee('data-filter="movie"', false)
            ->assertSee('data-filter="cinema"', false)->assertSee('data-filter="date"', false)
            ->assertSee('data-movie-search', false)
            ->assertSeeInOrder(['data-movie-search', 'data-movie-menu'], false)
            ->assertDontSee('data-movie-trigger', false)
            ->assertSee('counter-seat-map')->assertSee('data-member-input', false);
        $this->get(route('admin.food-orders.create'))->assertOk()->assertSee('Nước suối');
        $this->get(route('admin.food-orders.index'))->assertOk()->assertSee('Bán tại quầy')->assertSee('Lịch sử bắp nước');
    }

    public function test_walk_in_customer_can_create_a_normal_member_account_during_counter_sale(): void
    {
        [$show, $seats] = $this->show();
        $defaultLevelId = MembershipLevel::active()->where('min_points', 0)->value('id');
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $show->room->cinema_id]);
        $this->actingAs($staff)->get(route('admin.tickets.create', ['showtime_id' => $show->id]))->assertOk()
            ->assertSee('Khách muốn tạo tài khoản thành viên')
            ->assertSee('data-guest-registration', false);

        $this->postJson(route('admin.tickets.register-customer'), [
            'name' => 'Nguyễn Khách Mới', 'email' => 'new-counter@example.test', 'phone' => '0912345678',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password',
        ])->assertCreated()->assertJsonPath('customer.name', 'Nguyễn Khách Mới')
            ->assertJsonPath('customer.email', 'new-counter@example.test')
            ->assertJsonMissingPath('customer.password');

        $this->assertAuthenticatedAs($staff);
        $customer = User::where('email', 'new-counter@example.test')->firstOrFail();
        $this->assertSame('customer', $customer->role);
        $this->assertSame('active', $customer->status);
        $this->assertTrue((bool) $customer->is_active);
        $this->assertEquals($defaultLevelId, $customer->membership_level_id);
        $this->assertSame('0912345678', $customer->phone);
        $this->assertTrue(Hash::check('customer-password', $customer->password));

        $this->postCounterTicket([
            'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'customer_type' => 'member', 'user_id' => $customer->id,
            'sale_token' => (string) Str::uuid(),
        ])->assertRedirect();
        $this->assertEquals($customer->id, Ticket::firstOrFail()->user_id);
        $this->assertAuthenticatedAs($staff);
    }

    public function test_counter_customer_registration_uses_public_uniqueness_and_password_rules(): void
    {
        [$show] = $this->show();
        User::factory()->create(['role' => 'customer', 'email' => 'taken@example.test', 'phone' => '0901234567']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $show->room->cinema_id]);
        $this->actingAs($staff)->postJson(route('admin.tickets.register-customer'), [
            'name' => 'Khách bị trùng', 'email' => 'taken@example.test', 'phone' => '0901234567',
            'password' => 'short', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone', 'password']);
        $this->assertDatabaseCount('users', 2);
        $this->assertAuthenticatedAs($staff);
    }

    public function test_counter_customer_registration_requires_ticket_management_permission(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp không có quyền', 'address' => 'A', 'city' => 'HCM']);
        $staff = User::factory()->create([
            'role' => 'staff', 'cinema_id' => $cinema->id,
            'admin_permissions' => ['dashboard.view'],
        ]);
        $this->actingAs($staff)->postJson(route('admin.tickets.register-customer'), [
            'name' => 'Không được tạo', 'email' => 'forbidden@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'forbidden@example.test']);
    }

    public function test_counter_sales_prioritize_the_open_shifts_cinema(): void
    {
        [$show] = $this->show();
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $show->room->cinema_id]);
        $this->actingAs($staff);
        $this->openTestShift($staff->cinema_id);

        $this->get(route('admin.tickets.create'))->assertOk()
            ->assertSee('data-shift-cinema-id="'.$staff->cinema_id.'"', false);
        $this->get(route('admin.food-orders.create'))->assertOk()
            ->assertSee('Ca #')->assertSee($staff->cinema->name);
        $this->get(route('admin.tickets.create', ['showtime_id' => $show->id]))->assertOk()
            ->assertSee('data-shift-cinema-id="'.$staff->cinema_id.'"', false)
            ->assertSee('value="'.$show->room->cinema_id.'" selected', false);
    }

    public function test_admin_and_manager_can_sell_into_an_open_staff_shift_from_its_report(): void
    {
        [$show, $seats] = $this->show();
        $cinemaId = $show->room->cinema_id;
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinemaId]);
        $admin = User::factory()->create(['role' => 'admin']);
        $manager = User::factory()->create(['role' => 'manager', 'cinema_id' => $cinemaId]);
        $shift = CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinemaId,
            'opening_cash' => 0, 'opened_at' => now()]);
        $product = FoodItem::create(['name' => 'Combo bán trong ca', 'price' => 35000, 'status' => 'available']);

        $this->actingAs($admin)->get(route('admin.cashier-shifts.show', $shift))->assertOk()
            ->assertSee(route('admin.tickets.create', ['shift_id' => $shift->id]))
            ->assertSee(route('admin.food-orders.create', ['shift_id' => $shift->id]));
        $this->get(route('admin.tickets.create', ['shift_id' => $shift->id, 'showtime_id' => $show->id]))
            ->assertOk()->assertSee('name="shift_id" value="'.$shift->id.'"', false)
            ->assertSee('Ca #'.$shift->id);
        $this->getJson(route('admin.tickets.showtime-options', [
            'shift_id' => $shift->id, 'stage' => 'cinemas', 'movie_id' => $show->movie_id,
        ]))->assertOk()->assertJsonPath('options.0.value', $cinemaId);
        $this->post(route('admin.tickets.store'), [
            'shift_id' => $shift->id, 'showtime_id' => $show->id, 'seat_ids' => [$seats[0]->id],
            'sale_token' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received' => 100000,
        ])->assertRedirect();
        $this->assertDatabaseHas('orders', ['cashier_shift_id' => $shift->id, 'sold_by' => $admin->id]);

        $this->actingAs($manager)->get(route('admin.food-orders.create', ['shift_id' => $shift->id]))
            ->assertOk()->assertSee('Ca #'.$shift->id);
        $this->post(route('admin.food-orders.store'), [
            'shift_id' => $shift->id, 'sale_token' => (string) Str::uuid(),
            'items' => [$product->id => 1], 'payment_method' => 'cash', 'cash_received' => 50000,
        ])->assertRedirect();
        $this->assertDatabaseHas('orders', ['cashier_shift_id' => $shift->id, 'sold_by' => $manager->id]);
    }

    public function test_selected_shift_cannot_be_used_by_staff_remote_manager_or_after_closing(): void
    {
        [$show, $seats] = $this->show();
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $show->room->cinema_id]);
        $shift = CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $show->room->cinema_id,
            'opening_cash' => 0, 'opened_at' => now()]);
        $sale = ['shift_id' => $shift->id, 'showtime_id' => $show->id,
            'seat_ids' => [$seats[0]->id], 'sale_token' => (string) Str::uuid(),
            'payment_method' => 'cash', 'cash_received' => 100000];

        $this->actingAs($staff)->post(route('admin.tickets.store'), $sale)->assertForbidden();
        $other = Cinema::create(['name' => 'Rạp ngoài phạm vi', 'address' => 'B', 'city' => 'HCM']);
        $remoteManager = User::factory()->create(['role' => 'manager', 'cinema_id' => $other->id]);
        $this->actingAs($remoteManager)->get(route('admin.tickets.create', ['shift_id' => $shift->id]))->assertForbidden();
        $this->post(route('admin.tickets.store'), $sale)->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $otherRoom = Room::create(['cinema_id' => $other->id, 'name' => 'Phòng khác', 'type' => '2D']);
        $otherShow = Showtime::create(['movie_id' => $show->movie_id, 'room_id' => $otherRoom->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2),
            'base_price' => 70000, 'status' => 'active']);
        $otherSeat = Seat::create(['room_id' => $otherRoom->id, 'seat_row' => 'A', 'seat_number' => 1]);
        $this->actingAs($admin)->post(route('admin.tickets.store'), array_replace($sale, [
            'showtime_id' => $otherShow->id, 'seat_ids' => [$otherSeat->id],
        ]))->assertSessionHasErrors('shift');
        $shift->update(['closed_at' => now()]);
        $this->get(route('admin.cashier-shifts.show', $shift))->assertOk()
            ->assertDontSee(route('admin.tickets.create', ['shift_id' => $shift->id]));
        $this->post(route('admin.tickets.store'), $sale)->assertSessionHasErrors('shift');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_admin_shift_only_suggests_movies_and_showtimes_at_the_shift_cinema(): void
    {
        [$shiftShow] = $this->show();
        $otherCinema = Cinema::create(['name' => 'Rạp ngoài ca', 'address' => 'B', 'city' => 'HCM']);
        $otherRoom = Room::create(['cinema_id' => $otherCinema->id, 'name' => 'Phòng khác', 'type' => '2D', 'total_seats' => 1]);
        $otherMovie = Movie::create(['title' => 'Phim chỉ có ở rạp khác', 'duration' => 90, 'status' => 'now_showing']);
        Showtime::create(['movie_id' => $otherMovie->id, 'room_id' => $otherRoom->id,
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHours(2), 'base_price' => 70000, 'status' => 'active']);
        Showtime::create(['movie_id' => $shiftShow->movie_id, 'room_id' => $otherRoom->id,
            'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHours(2), 'base_price' => 70000, 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $this->openTestShift($shiftShow->room->cinema_id);

        $this->get(route('admin.tickets.create'))->assertOk()
            ->assertSee($shiftShow->movie->title)->assertDontSee($otherMovie->title)
            ->assertSee('data-shift-cinema-id="'.$shiftShow->room->cinema_id.'"', false);
        $this->getJson(route('admin.tickets.showtime-options', ['stage' => 'cinemas', 'movie_id' => $otherMovie->id]))
            ->assertOk()->assertJsonCount(0, 'options');
        $this->getJson(route('admin.tickets.showtime-options', ['stage' => 'cinemas', 'movie_id' => $shiftShow->movie_id]))
            ->assertOk()->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.value', $shiftShow->room->cinema_id);
    }

    public function test_counter_showtime_picker_only_returns_now_showing_movies_and_sellable_sessions(): void
    {
        [$show, $seats] = $this->show();
        $room = $show->room;
        $upcomingMovie = Movie::create(['title'=>'Phim chưa chiếu', 'duration'=>90, 'status'=>'upcoming']);
        $upcomingShow = Showtime::create(['movie_id'=>$upcomingMovie->id, 'room_id'=>$room->id,
            'start_time'=>now()->addDays(2), 'end_time'=>now()->addDays(2)->addHours(2), 'base_price'=>70000, 'status'=>'active']);
        $emptyMovie = Movie::create(['title'=>'Phim không có suất', 'duration'=>90, 'status'=>'now_showing']);
        $farMovie = Movie::create(['title'=>'Phim chỉ có lịch tháng sau', 'duration'=>90, 'status'=>'now_showing']);
        $farShow = Showtime::create(['movie_id'=>$farMovie->id, 'room_id'=>$room->id,
            'start_time'=>now()->addDays(8), 'end_time'=>now()->addDays(8)->addHours(2), 'base_price'=>70000, 'status'=>'active']);
        $cancelled = Showtime::create(['movie_id'=>$show->movie_id, 'room_id'=>$room->id,
            'start_time'=>now()->addDay()->addHour(), 'end_time'=>now()->addDay()->addHours(3), 'base_price'=>70000, 'status'=>'cancelled']);
        Showtime::create(['movie_id'=>$show->movie_id, 'room_id'=>$room->id,
            'start_time'=>now()->subHour(), 'end_time'=>now()->addHour(), 'base_price'=>70000, 'status'=>'active']);

        $this->actingAs($this->staff());
        $this->get(route('admin.tickets.create'))->assertOk()
            ->assertSee($show->movie->title)->assertDontSee($upcomingMovie->title)
            ->assertDontSee($emptyMovie->title)->assertDontSee($farMovie->title);
        $this->get(route('admin.tickets.create', ['showtime_id'=>$upcomingShow->id]))
            ->assertOk()->assertDontSee('counter-showtime-summary', false);
        $this->get(route('admin.tickets.create', ['showtime_id'=>$cancelled->id]))
            ->assertOk()->assertDontSee('counter-showtime-summary', false);
        $this->get(route('admin.tickets.create', ['showtime_id'=>$farShow->id]))
            ->assertOk()->assertDontSee('counter-showtime-summary', false);
        $this->postCounterTicket( ['showtime_id'=>$farShow->id, 'seat_ids'=>[$seats[0]->id],
            'sale_token'=>(string) Str::uuid()])->assertSessionHasErrors('showtime_id');

        $url = route('admin.tickets.showtime-options');
        $this->getJson($url.'?'.http_build_query(['stage'=>'cinemas', 'movie_id'=>$show->movie_id]))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.value', $room->cinema_id);
        $this->getJson($url.'?'.http_build_query(['stage'=>'rooms', 'movie_id'=>$show->movie_id, 'cinema_id'=>$room->cinema_id]))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.value', $room->id);
        $this->getJson($url.'?'.http_build_query(['stage'=>'dates', 'movie_id'=>$show->movie_id,
            'cinema_id'=>$room->cinema_id, 'room_id'=>$room->id]))
            ->assertOk()->assertJsonCount(1, 'options');
        $this->getJson($url.'?'.http_build_query(['stage'=>'showtimes', 'movie_id'=>$show->movie_id,
            'cinema_id'=>$room->cinema_id, 'room_id'=>$room->id, 'date'=>$show->start_time->format('Y-m-d')]))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.value', $show->id);
        $this->getJson($url.'?'.http_build_query(['stage'=>'cinemas', 'movie_id'=>$upcomingMovie->id]))
            ->assertOk()->assertJsonCount(0, 'options');
        $this->actingAs(User::factory()->create(['role'=>'customer']))
            ->getJson($url.'?'.http_build_query(['stage'=>'cinemas', 'movie_id'=>$show->movie_id]))->assertForbidden();
    }

    public function test_selected_counter_showtime_displays_movie_poster_and_screening_details(): void
    {
        [$show] = $this->show();
        $show->movie->update([
            'poster_path' => 'https://example.test/poster.jpg',
            'genre' => 'Hành động',
            'age_rating' => 'T13',
            'description' => 'Nội dung phim thử.',
            'director' => 'Đạo diễn thử',
        ]);

        $this->actingAs($this->staff())
            ->get(route('admin.tickets.create', ['showtime_id' => $show->id]))
            ->assertOk()
            ->assertSee('counter-showtime-summary__poster', false)
            ->assertSee('src="https://example.test/poster.jpg"', false)
            ->assertSee('alt="Poster phim Phim thử"', false)
            ->assertSee('Hành động')
            ->assertSee('T13')
            ->assertSee('90 phút')
            ->assertSee('Suất chiếu</dt>', false)
            ->assertSee($show->room->cinema->name)
            ->assertSee($show->start_time->format('d/m/Y'))
            ->assertSee($show->start_time->format('H:i'))
            ->assertDontSee('Nội dung phim thử.')
            ->assertDontSee('Đạo diễn thử')
            ->assertDontSee('Phòng chiếu</dt>', false)
            ->assertDontSee('Giá vé cơ bản</dt>', false);
    }

    public function test_member_suggestions_are_limited_to_active_customers_and_require_ticket_permission(): void
    {
        $staff = $this->staff();
        $match = User::factory()->create(['role'=>'customer','name'=>'Nguyễn An','email'=>'an.member@example.test','phone'=>'0901234567']);
        $blocked = User::factory()->create(['role'=>'customer','name'=>'Nguyễn Bình','status'=>'blocked']);
        $inactive = User::factory()->create(['role'=>'customer','name'=>'Nguyễn Chi','is_active'=>false]);
        $manager = User::factory()->create(['role'=>'manager','name'=>'Nguyễn Quản lý']);

        $this->actingAs($staff)
            ->getJson(route('admin.tickets.member-search', ['q'=>'Nguyễn']))
            ->assertOk()->assertJsonPath('members.0.id', $match->id)
            ->assertJsonMissing(['id'=>$blocked->id])
            ->assertJsonMissing(['id'=>$inactive->id])
            ->assertJsonMissing(['id'=>$manager->id]);
        $this->getJson(route('admin.tickets.member-search', ['q'=>'090123']))
            ->assertOk()->assertJsonPath('members.0.id', $match->id);
        $this->getJson(route('admin.tickets.member-search', ['q'=>'N']))
            ->assertOk()->assertJsonCount(0, 'members');

        User::factory()->count(10)->create(['role'=>'customer','name'=>'Nguyễn Thêm']);
        $this->getJson(route('admin.tickets.member-search', ['q'=>'Nguyễn']))
            ->assertOk()->assertJsonCount(8, 'members');
        $this->actingAs(User::factory()->create(['role'=>'customer']))
            ->getJson(route('admin.tickets.member-search', ['q'=>'Nguyễn']))->assertForbidden();
    }

    public function test_member_choice_requires_a_valid_account_and_guest_choice_ignores_member_id(): void
    {
        [$show, $seats] = $this->show();
        $member = User::factory()->create(['role'=>'customer']);
        $blocked = User::factory()->create(['role'=>'customer', 'status'=>'blocked']);
        $this->actingAs($this->staff());

        $this->postCounterTicket( [
            'showtime_id'=>$show->id, 'seat_ids'=>[$seats[0]->id],
            'customer_type'=>'member', 'sale_token'=>(string) Str::uuid(),
        ])->assertSessionHasErrors('user_id');

        $this->postCounterTicket( [
            'showtime_id'=>$show->id, 'seat_ids'=>[$seats[0]->id],
            'customer_type'=>'member', 'user_id'=>$blocked->id, 'sale_token'=>(string) Str::uuid(),
        ])->assertSessionHasErrors('user_id');

        $this->postCounterTicket( [
            'showtime_id'=>$show->id, 'seat_ids'=>[$seats[0]->id],
            'customer_type'=>'guest', 'user_id'=>$member->id, 'sale_token'=>(string) Str::uuid(),
        ])->assertRedirect();
        $this->assertDatabaseHas('tickets', ['seat_id'=>$seats[0]->id, 'user_id'=>null]);
    }
}
