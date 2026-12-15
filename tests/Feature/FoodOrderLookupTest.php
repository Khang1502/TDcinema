<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\FoodOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoodOrderLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_scan_the_exact_pickup_qr_without_marking_food_as_delivered(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp nhận đồ', 'address' => 'A', 'city' => 'HCM']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        $sale = Order::create(['cinema_id' => $cinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 25000]);
        $food = FoodOrder::create(['order_id' => $sale->id, 'total_price' => 25000,
            'pickup_code' => $sale->qr_token, 'status' => 'completed']);

        $this->actingAs($staff)->get(route('admin.food-orders.index'))->assertOk()
            ->assertSee('SOÁT BẮP NƯỚC NHANH')->assertSee('Quét QR bằng camera')
            ->assertSee('action="'.route('admin.food-orders.lookup').'"', false);

        $compactCode = strtolower(str_replace('-', '', $sale->receiptCode()));
        $this->post(route('admin.food-orders.lookup'), ['code' => $compactCode])
            ->assertRedirect(route('admin.food-orders.show', $food).'#food-items-title');
        $this->assertNull($food->fresh()->fulfilled_at);
        $this->assertDatabaseCount('food_fulfillments', 0);
    }

    public function test_lookup_rejects_other_cinema_partial_and_ambiguous_codes(): void
    {
        $ownCinema = Cinema::create(['name' => 'Rạp của nhân viên', 'address' => 'A', 'city' => 'HCM']);
        $otherCinema = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $ownCinema->id]);
        $otherSale = Order::create(['cinema_id' => $otherCinema->id, 'source' => 'counter',
            'status' => 'paid', 'total_amount' => 25000]);
        FoodOrder::create(['order_id' => $otherSale->id, 'total_price' => 25000,
            'pickup_code' => $otherSale->qr_token, 'status' => 'completed']);
        $this->actingAs($staff)->post(route('admin.food-orders.lookup'), ['code' => $otherSale->receiptCode()])
            ->assertSessionHasErrors('code');
        $this->post(route('admin.food-orders.lookup'), ['code' => substr($otherSale->receiptCode(), 0, 8)])
            ->assertSessionHasErrors('code');

        foreach ([1, 2] as $index) {
            $sale = Order::create(['cinema_id' => $ownCinema->id, 'source' => 'counter',
                'status' => 'paid', 'total_amount' => 25000]);
            FoodOrder::create(['order_id' => $sale->id, 'total_price' => 25000,
                'pickup_code' => 'SHARED-FOOD-CODE', 'status' => 'completed']);
        }
        $this->post(route('admin.food-orders.lookup'), ['code' => 'SHARED-FOOD-CODE'])
            ->assertSessionHasErrors('code');
    }
}
