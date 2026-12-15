<?php

namespace App\Services;

use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class InventoryAvailabilityService
{
    /** @return array<int, int> Maximum individually selectable quantity for each product. */
    public function limitsForCinema(int $cinemaId, iterable $productIds): array
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)
            ->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $max = (int) config('booking_limits.quantity_per_food_item');
        $tables = array_map(fn (string $table) => Schema::hasTable($table), [
            'inventory_items', 'cinema_stocks', 'inventory_movements', 'food_recipe_ingredients',
        ]);
        if (! in_array(true, $tables, true)) {
            return array_fill_keys($ids, $max);
        }
        if (in_array(false, $tables, true)) {
            return array_fill_keys($ids, 0);
        }

        $products = FoodItem::whereIn('id', $ids)->get(['id', 'inventory_recipe_verified_at'])->keyBy('id');
        $recipes = FoodRecipeIngredient::whereIn('food_item_id', $ids)
            ->get(['food_item_id', 'inventory_item_id', 'quantity_milli'])->groupBy('food_item_id');
        $itemIds = $recipes->flatten()->pluck('inventory_item_id')->unique()->all();
        $stocks = CinemaStock::where('cinema_id', $cinemaId)
            ->whereIn('inventory_item_id', $itemIds)->pluck('quantity_milli', 'inventory_item_id');

        $limits = [];
        foreach ($ids as $id) {
            $product = $products->get($id);
            $recipe = $recipes->get($id, collect());
            if (! $product || $recipe->isEmpty() !== ($product->inventory_recipe_verified_at === null)) {
                $limits[$id] = 0;
                continue;
            }
            if ($recipe->isEmpty()) {
                $limits[$id] = $max;
                continue;
            }
            $limit = $max;
            foreach ($recipe as $ingredient) {
                $needed = (int) $ingredient->quantity_milli;
                if ($needed < 1) {
                    $limit = 0;
                    break;
                }
                $limit = min($limit, intdiv((int) ($stocks[$ingredient->inventory_item_id] ?? 0), $needed));
            }
            $limits[$id] = max(0, $limit);
        }

        return $limits;
    }

    /** Fast pre-check for the UI and payment entry; final sale still locks and deducts stock. */
    public function assertAvailable(int $cinemaId, array $quantities): void
    {
        $selected = collect($quantities)->mapWithKeys(fn ($quantity, $id) => [(int) $id => (int) $quantity])
            ->filter(fn ($quantity) => $quantity > 0);
        if ($selected->isEmpty()) {
            return;
        }
        $limits = $this->limitsForCinema($cinemaId, $selected->keys());
        foreach ($selected as $id => $quantity) {
            if ($quantity > ($limits[$id] ?? 0)) {
                throw ValidationException::withMessages([
                    'items' => 'Sản phẩm đã hết hoặc không đủ nguyên liệu tại rạp này. Vui lòng giảm số lượng hoặc chọn món khác.',
                ]);
            }
        }
        if (! Schema::hasTable('food_recipe_ingredients')) {
            return;
        }

        $recipes = FoodRecipeIngredient::whereIn('food_item_id', $selected->keys())
            ->get(['food_item_id', 'inventory_item_id', 'quantity_milli']);
        $needs = [];
        foreach ($recipes as $recipe) {
            $id = (int) $recipe->inventory_item_id;
            $needs[$id] = ($needs[$id] ?? 0)
                + (int) $recipe->quantity_milli * $selected[$recipe->food_item_id];
        }
        $stocks = CinemaStock::where('cinema_id', $cinemaId)
            ->whereIn('inventory_item_id', array_keys($needs))
            ->pluck('quantity_milli', 'inventory_item_id');
        foreach ($needs as $itemId => $needed) {
            if ((int) ($stocks[$itemId] ?? 0) < $needed) {
                throw ValidationException::withMessages([
                    'items' => 'Các combo đã chọn dùng chung nguyên liệu nhưng tồn kho không đủ. Vui lòng giảm số lượng.',
                ]);
            }
        }
    }
}
