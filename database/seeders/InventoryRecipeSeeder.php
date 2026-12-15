<?php

namespace Database\Seeders;

use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InventoryRecipeSeeder extends Seeder
{
    /** Whole portions from menu descriptions; Capybara accessories: https://www.galaxycine.vn/product/capybara/ */
    private const RECIPES = [
        'Combo Bắp Nước Lớn' => ['Bắp rang bơ lớn' => 1, 'Nước ngọt' => 2],
        'Zootopia Set' => ['Ly phim Zootopia' => 1, 'Bắp ngọt' => 1, 'Nước ngọt' => 1],
        'Zootopia Set Extra Premium' => ['Ly phim Zootopia' => 1, 'Bắp ngọt' => 1, 'Nước ngọt' => 1, 'Phần Extra Premium Zootopia' => 1],
        'Jujutsu Kaisen Bobblehead Set Extra' => ['Blindbox Jujutsu Kaisen' => 1, 'Nước ngọt size L' => 1, 'Bắp ngọt' => 1, 'Snack tự chọn' => 1],
        'Jujutsu Kaisen Bobblehead Set' => ['Blindbox Jujutsu Kaisen' => 1, 'Nước ngọt size L' => 1, 'Bắp ngọt' => 1],
        'Capybara Set' => ['Ly nước Capybara' => 1, 'Bộ Topper Capybara (4 món)' => 1,
            'Balo ếch xanh' => 1, 'Dây đeo Capybara' => 1, 'Ống hút Capybara' => 1,
            'Bắp ngọt' => 1, 'Nước ngọt size L' => 1],
        'Combo 2 Big' => ['Bắp rang bơ lớn' => 1, 'Pepsi cỡ lớn' => 2],
        'Combo 2 Big Extra' => ['Bắp rang bơ lớn' => 1, 'Pepsi cỡ lớn' => 2, 'Snack tự chọn' => 1],
        'Combo Friends 1 Big' => ['Bắp rang bơ' => 1, 'Pepsi' => 3, 'Snack tự chọn' => 1],
        'Combo Friends 2 Big' => ['Bắp rang bơ' => 2, 'Pepsi' => 4, 'Snack tự chọn' => 2],
        'Combo 1 Big' => ['Bắp rang bơ' => 1, 'Pepsi' => 1],
        'Combo 1 Big Extra' => ['Bắp rang bơ' => 1, 'Pepsi' => 1, 'Snack tự chọn' => 1],
        'Combo D&D Dice Tower Promotion 199K' => ['Ly D&D Dice Tower' => 1],
        'Combo Optimus Prime 1 - Promotion 199' => ['Mô hình OP Head' => 1, 'Nước ngọt size L' => 1, 'Hộp bắp' => 1],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $foods = FoodItem::query()->whereIn('name', array_keys(self::RECIPES))
                ->orderBy('id')->lockForUpdate()->get();
            $names = collect(self::RECIPES)->flatMap(fn (array $recipe) => array_keys($recipe))
                ->unique()->values()->all();
            $items = InventoryItem::query()->whereIn('name', $names)->where('active', true)
                ->get()->keyBy('name');

            foreach ($foods as $food) {
                foreach (self::RECIPES[$food->name] as $name => $quantity) {
                    if (! $items->has($name)) {
                        throw new RuntimeException("Thiếu mã nguyên liệu {$name} cho {$food->name}.");
                    }
                    if ($items[$name]->unit !== 'piece' || $quantity < 1) {
                        throw new RuntimeException("Đơn vị hoặc định lượng của {$name} không hợp lệ.");
                    }
                }
            }

            foreach ($foods as $food) {
                $hasRows = FoodRecipeIngredient::where('food_item_id', $food->id)->exists();
                if ($food->inventory_recipe_verified_at !== null && $hasRows) {
                    continue;
                }
                if ($food->inventory_recipe_verified_at !== null || $hasRows) {
                    throw new RuntimeException("Công thức của {$food->name} đã được sửa dở; không ghi đè.");
                }

                $now = now();
                $rows = [];
                foreach (self::RECIPES[$food->name] as $name => $quantity) {
                    $rows[] = [
                        'food_item_id' => $food->id,
                        'inventory_item_id' => $items[$name]->id,
                        'quantity_milli' => $quantity * 1000,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('food_recipe_ingredients')->insert($rows);
                $food->forceFill(['inventory_recipe_verified_at' => $now])->save();
            }
        }, 3);
    }
}
