<?php

namespace Tests\Feature;

use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FoodHistoryProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_rejects_deleting_a_sold_food_item(): void
    {
        [$product] = $this->sale();

        $this->expectException(QueryException::class);
        DB::table('food_items')->where('id', $product->id)->delete();
    }

    public function test_database_rejects_deleting_a_food_order_with_items(): void
    {
        [, $order] = $this->sale();

        $this->expectException(QueryException::class);
        DB::table('food_orders')->where('id', $order->id)->delete();
    }

    private function sale(): array
    {
        $product = FoodItem::create(['name' => 'Combo lưu lịch sử', 'price' => 50000, 'status' => 'available']);
        $order = FoodOrder::create(['total_price' => 50000, 'status' => 'completed']);
        FoodOrderItem::create(['food_order_id' => $order->id, 'food_item_id' => $product->id,
            'quantity' => 1, 'price' => 50000, 'product_name' => $product->name]);

        return [$product, $order];
    }
}
