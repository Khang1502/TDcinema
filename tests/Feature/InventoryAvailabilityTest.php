<?php

namespace Tests\Feature;

use App\Models\Cinema;
use App\Models\CashierShift;
use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Services\InventoryAvailabilityService;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_limits_are_cinema_specific_and_shared_ingredients_are_checked_together(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp kho', 'address' => 'A', 'city' => 'HCM']);
        $other = Cinema::create(['name' => 'Rạp khác', 'address' => 'B', 'city' => 'HCM']);
        $corn = InventoryItem::create(['name' => 'Bắp', 'unit' => 'piece', 'active' => true]);
        $drink = InventoryItem::create(['name' => 'Nước', 'unit' => 'piece', 'active' => true]);
        $combo = FoodItem::create(['name' => 'Bắp nước', 'price' => 50000, 'status' => 'available']);
        $popcorn = FoodItem::create(['name' => 'Bắp riêng', 'price' => 30000, 'status' => 'available']);
        $legacy = FoodItem::create(['name' => 'Món cũ', 'price' => 10000, 'status' => 'available']);
        FoodRecipeIngredient::create(['food_item_id' => $combo->id, 'inventory_item_id' => $corn->id, 'quantity_milli' => 1000]);
        FoodRecipeIngredient::create(['food_item_id' => $combo->id, 'inventory_item_id' => $drink->id, 'quantity_milli' => 1000]);
        FoodRecipeIngredient::create(['food_item_id' => $popcorn->id, 'inventory_item_id' => $corn->id, 'quantity_milli' => 1000]);
        $combo->forceFill(['inventory_recipe_verified_at' => now()])->save();
        $popcorn->forceFill(['inventory_recipe_verified_at' => now()])->save();
        $availability = app(InventoryAvailabilityService::class);

        $this->assertSame([$combo->id => 0, $popcorn->id => 0, $legacy->id => 10],
            $availability->limitsForCinema($cinema->id, [$combo->id, $popcorn->id, $legacy->id]));

        CinemaStock::create(['cinema_id' => $cinema->id, 'inventory_item_id' => $corn->id, 'quantity_milli' => 2000]);
        CinemaStock::create(['cinema_id' => $cinema->id, 'inventory_item_id' => $drink->id, 'quantity_milli' => 1000]);
        $this->assertSame([$combo->id => 1, $popcorn->id => 2],
            $availability->limitsForCinema($cinema->id, [$combo->id, $popcorn->id]));
        $this->assertSame([$combo->id => 0], $availability->limitsForCinema($other->id, [$combo->id]));
        $availability->assertAvailable($cinema->id, [$combo->id => 1, $popcorn->id => 1]);
        try {
            $availability->assertAvailable($cinema->id, [$combo->id => 1, $popcorn->id => 2]);
            $this->fail('Shared stock must prevent an oversized mixed selection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->assertSame(0, InventoryMovement::count());
    }

    public function test_counter_quantity_controls_follow_the_shift_cinemas_stock(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp bán hàng', 'address' => 'A', 'city' => 'HCM']);
        $staff = User::factory()->create(['role' => 'staff', 'cinema_id' => $cinema->id]);
        CashierShift::create(['cashier_id' => $staff->id, 'cinema_id' => $cinema->id,
            'opening_cash' => 0, 'opened_at' => now()]);
        $ingredient = InventoryItem::create(['name' => 'Ly bán hàng', 'unit' => 'piece', 'active' => true]);
        $product = FoodItem::create(['name' => 'Combo bán hàng', 'price' => 30000, 'status' => 'available']);
        FoodRecipeIngredient::create(['food_item_id' => $product->id,
            'inventory_item_id' => $ingredient->id, 'quantity_milli' => 1000]);
        $product->forceFill(['inventory_recipe_verified_at' => now()])->save();

        $this->actingAs($staff)->get(route('admin.tickets.create'))
            ->assertOk()->assertSee('Sản phẩm này đã hết hàng tại rạp đang trực')
            ->assertSee('max="0" disabled', false);
        $this->get(route('admin.food-orders.create'))->assertOk()
            ->assertSee('Sản phẩm này đã hết hàng tại rạp đang trực')->assertSee('max="0" disabled', false);

        app(InventoryService::class)->setCount($cinema->id, $ingredient->id, 150000,
            'qa-counter-stock-150', $staff->id, 'Ghi tồn để bán');
        $this->get(route('admin.tickets.create'))->assertOk()
            ->assertDontSee('Sản phẩm này đã hết hàng tại rạp đang trực')->assertSee('max="10"', false);
    }
}
