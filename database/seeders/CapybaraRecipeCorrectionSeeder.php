<?php

namespace Database\Seeders;

use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CapybaraRecipeCorrectionSeeder extends Seeder
{
    /** Source: https://www.galaxycine.vn/product/capybara/ */
    private const ADDITIONS = [
        'Ly nước Capybara', 'Bộ Topper Capybara (4 món)', 'Balo ếch xanh',
        'Dây đeo Capybara', 'Ống hút Capybara',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $food = FoodItem::where('name', 'Capybara Set')->lockForUpdate()->first();
            if (! $food) {
                return;
            }
            $rows = FoodRecipeIngredient::with('inventoryItem')
                ->where('food_item_id', $food->id)->lockForUpdate()->get();
            $actual = $rows->mapWithKeys(fn (FoodRecipeIngredient $row) => [
                $row->inventoryItem?->name ?? '' => $row->quantity_milli,
            ])->all();
            $old = ['Bắp ngọt' => 1000, 'Nước ngọt size L' => 1000];
            $complete = $old + array_fill_keys(self::ADDITIONS, 1000);
            if ($actual == $complete) {
                return;
            }
            if ($actual != $old || $food->inventory_recipe_verified_at === null) {
                throw new RuntimeException('Công thức Capybara Set đã thay đổi; không tự ghi đè.');
            }

            $items = InventoryItem::whereIn('name', self::ADDITIONS)->where('active', true)
                ->get()->keyBy('name');
            foreach (self::ADDITIONS as $name) {
                if (! $items->has($name) || $items[$name]->unit !== 'piece') {
                    throw new RuntimeException("Thiếu mã nguyên liệu {$name} cho Capybara Set.");
                }
            }
            $now = now();
            foreach (self::ADDITIONS as $name) {
                FoodRecipeIngredient::create([
                    'food_item_id' => $food->id,
                    'inventory_item_id' => $items[$name]->id,
                    'quantity_milli' => 1000,
                ]);
            }
            $food->forceFill(['inventory_recipe_verified_at' => $now])->save();
        }, 3);
    }
}
