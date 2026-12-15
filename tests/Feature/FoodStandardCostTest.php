<?php

namespace Tests\Feature;

use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoodStandardCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_cost_uses_snapshots_and_remains_unknown_if_any_line_has_no_cost(): void
    {
        $food = FoodItem::create(['name' => 'Combo giá vốn', 'price' => 50000, 'status' => 'available']);
        $order = FoodOrder::create(['total_price' => 175000, 'status' => 'completed']);
        $first = $order->items()->create(['food_item_id' => $food->id, 'quantity' => 2,
            'price' => 50000, 'unit_cost_price' => '12000.50']);
        $second = $order->items()->create(['food_item_id' => $food->id, 'quantity' => 3,
            'price' => 25000, 'unit_cost_price' => '5000.25']);

        $this->assertSame(3900175, $order->fresh()->knownStandardCostCents());
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.food-orders.show', $order))
            ->assertOk()->assertSee('Giá vốn chuẩn lúc bán')->assertSee('39.001,75 đ');
        $food->forceFill(['cost_price' => '99999.00'])->save();
        $this->assertSame(3900175, $order->fresh()->knownStandardCostCents());
        $second->update(['unit_cost_price' => null]);
        $this->assertNull($order->fresh()->knownStandardCostCents());
    }

    public function test_cost_migration_refuses_to_erase_configured_or_sold_cost(): void
    {
        $food = FoodItem::create(['name' => 'Combo có chứng từ vốn', 'price' => 50000, 'status' => 'available']);
        $food->forceFill(['cost_price' => '12000.50'])->save();

        $migration = require base_path('database/migrations/2026_12_06_000003_add_food_standard_cost.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_cost_migration_protects_sold_snapshot_even_when_catalog_cost_is_blank(): void
    {
        $food = FoodItem::create(['name' => 'Combo bán xong', 'price' => 50000, 'status' => 'available']);
        $order = FoodOrder::create(['total_price' => 50000, 'status' => 'completed']);
        $order->items()->create(['food_item_id' => $food->id, 'quantity' => 1,
            'price' => 50000, 'unit_cost_price' => '10000.00']);

        $migration = require base_path('database/migrations/2026_12_06_000003_add_food_standard_cost.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
