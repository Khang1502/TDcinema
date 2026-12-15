<?php

namespace App\Services;

use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Support\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function move(
        int $cinemaId,
        int $itemId,
        int $deltaMilli,
        string $type,
        string $eventKey,
        ?int $actorId,
        string $reason,
        ?string $purchaseTotalAmount = null,
        ?string $documentReference = null
    ): InventoryMovement {
        $purchaseTotalAmount = $purchaseTotalAmount === null || trim($purchaseTotalAmount) === ''
            ? null : trim($purchaseTotalAmount);
        $documentReference = $documentReference === null || trim($documentReference) === ''
            ? null : trim($documentReference);
        if (($purchaseTotalAmount === null) !== ($documentReference === null)
            || ($purchaseTotalAmount !== null && ($type !== 'receipt'
                || ! preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/', $purchaseTotalAmount)
                || MoneyAmount::toCents($purchaseTotalAmount) < 1))
            || ($documentReference !== null && mb_strlen($documentReference) > 120)) {
            throw ValidationException::withMessages(['purchase_total_amount' => 'Giá trị và mã phiếu nhập phải hợp lệ và đi cùng nhau.']);
        }
        if ($purchaseTotalAmount !== null) {
            if (! Schema::hasColumns('inventory_movements', ['purchase_total_amount', 'document_reference'])) {
                throw ValidationException::withMessages(['purchase_total_amount' => 'Schema chứng từ nhập kho chưa được cập nhật.']);
            }
            $purchaseTotalAmount = MoneyAmount::fromCents(MoneyAmount::toCents($purchaseTotalAmount));
        }
        // A return needs a verified, unprepared cancellation flow; a reason alone cannot restore stock.
        $positive = ['receipt', 'transfer_in'];
        $negative = ['issue', 'waste', 'sale', 'transfer_out'];
        if (($deltaMilli === 0 && $type !== 'count')
            || (! in_array($type, $positive, true) && ! in_array($type, $negative, true) && $type !== 'count')
            || (in_array($type, $positive, true) && $deltaMilli < 0)
            || (in_array($type, $negative, true) && $deltaMilli > 0)
            || trim($eventKey) === '' || strlen($eventKey) > 120
            || trim($reason) === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['quantity' => 'Biến động kho không hợp lệ.']);
        }

        return DB::transaction(function () use ($cinemaId, $itemId, $deltaMilli, $type, $eventKey, $actorId, $reason, $purchaseTotalAmount, $documentReference) {
            $existing = InventoryMovement::where('event_key', $eventKey)->first();
            if ($existing) {
                return $this->sameEvent($existing, $cinemaId, $itemId, $deltaMilli, $type, $actorId, $reason,
                    $purchaseTotalAmount, $documentReference);
            }
            if (! InventoryItem::whereKey($itemId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['item' => 'Nguyên liệu hoặc sản phẩm kho đã ngừng dùng.']);
            }
            DB::table('cinema_stocks')->insertOrIgnore([
                'cinema_id' => $cinemaId, 'inventory_item_id' => $itemId,
                'quantity_milli' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stock = CinemaStock::where('cinema_id', $cinemaId)
                ->where('inventory_item_id', $itemId)->lockForUpdate()->firstOrFail();
            $existing = InventoryMovement::where('event_key', $eventKey)->lockForUpdate()->first();
            if ($existing) {
                return $this->sameEvent($existing, $cinemaId, $itemId, $deltaMilli, $type, $actorId, $reason,
                    $purchaseTotalAmount, $documentReference);
            }
            $current = (int) $stock->quantity_milli;
            if ($deltaMilli < -$current || ($deltaMilli > 0 && $deltaMilli > PHP_INT_MAX - $current)) {
                throw ValidationException::withMessages(['quantity' => 'Tồn kho không đủ hoặc số lượng vượt giới hạn.']);
            }
            $after = $current + $deltaMilli;
            $stock->update(['quantity_milli' => $after]);

            $attributes = [
                'cinema_id' => $cinemaId, 'inventory_item_id' => $itemId,
                'actor_id' => $actorId, 'event_key' => $eventKey, 'type' => $type,
                'delta_milli' => $deltaMilli, 'balance_after_milli' => $after,
                'reason' => $reason, 'created_at' => now(),
            ];
            if ($purchaseTotalAmount !== null) {
                $attributes['purchase_total_amount'] = $purchaseTotalAmount;
                $attributes['document_reference'] = $documentReference;
            }

            return InventoryMovement::create($attributes);
        }, 3);
    }

    /**
     * Move stock between cinemas as one transaction with a paired audit trail.
     *
     * @return array{0: InventoryMovement, 1: InventoryMovement}
     */
    public function transfer(
        int $fromCinemaId,
        int $toCinemaId,
        int $itemId,
        int $quantityMilli,
        string $eventKey,
        ?int $actorId,
        string $reason
    ): array {
        if ($fromCinemaId === $toCinemaId || $quantityMilli < 1
            || $quantityMilli > 1000000000000
            || trim($eventKey) === '' || strlen($eventKey) > 116
            || trim($reason) === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['quantity' => 'Điều chuyển kho không hợp lệ.']);
        }

        return DB::transaction(function () use (
            $fromCinemaId, $toCinemaId, $itemId, $quantityMilli, $eventKey, $actorId, $reason
        ) {
            $outKey = $eventKey.':out';
            $inKey = $eventKey.':in';
            $out = InventoryMovement::where('event_key', $outKey)->lockForUpdate()->first();
            $in = InventoryMovement::where('event_key', $inKey)->lockForUpdate()->first();
            if ($out || $in) {
                if (! $out || ! $in) {
                    throw ValidationException::withMessages(['event_key' => 'Điều chuyển thiếu một vế; cần đối soát sổ kho.']);
                }

                return [
                    $this->sameEvent($out, $fromCinemaId, $itemId, -$quantityMilli,
                        'transfer_out', $actorId, $reason),
                    $this->sameEvent($in, $toCinemaId, $itemId, $quantityMilli,
                        'transfer_in', $actorId, $reason),
                ];
            }

            if (! InventoryItem::whereKey($itemId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['item' => 'Nguyên liệu hoặc sản phẩm kho đã ngừng dùng.']);
            }
            foreach ([$fromCinemaId, $toCinemaId] as $cinemaId) {
                DB::table('cinema_stocks')->insertOrIgnore([
                    'cinema_id' => $cinemaId, 'inventory_item_id' => $itemId,
                    'quantity_milli' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            CinemaStock::where('inventory_item_id', $itemId)
                ->whereIn('cinema_id', [$fromCinemaId, $toCinemaId])
                ->orderBy('cinema_id')->lockForUpdate()->get();

            return [
                $this->move($fromCinemaId, $itemId, -$quantityMilli,
                    'transfer_out', $outKey, $actorId, $reason),
                $this->move($toCinemaId, $itemId, $quantityMilli,
                    'transfer_in', $inKey, $actorId, $reason),
            ];
        }, 3);
    }

    /**
     * Record an observed physical balance and its signed variance under the stock row lock.
     */
    public function setCount(
        int $cinemaId,
        int $itemId,
        int $actualMilli,
        string $eventKey,
        ?int $actorId,
        string $reason
    ): InventoryMovement {
        if ($actualMilli < 0 || $actualMilli > 1000000000000) {
            throw ValidationException::withMessages(['quantity' => 'Số thực đếm không hợp lệ.']);
        }

        return DB::transaction(function () use ($cinemaId, $itemId, $actualMilli, $eventKey, $actorId, $reason) {
            $existing = InventoryMovement::where('event_key', $eventKey)->lockForUpdate()->first();
            if ($existing) {
                return $this->sameCountEvent($existing, $cinemaId, $itemId, $actualMilli, $actorId, $reason);
            }

            DB::table('cinema_stocks')->insertOrIgnore([
                'cinema_id' => $cinemaId, 'inventory_item_id' => $itemId,
                'quantity_milli' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stock = CinemaStock::where('cinema_id', $cinemaId)
                ->where('inventory_item_id', $itemId)->lockForUpdate()->firstOrFail();
            $existing = InventoryMovement::where('event_key', $eventKey)->lockForUpdate()->first();
            if ($existing) {
                return $this->sameCountEvent($existing, $cinemaId, $itemId, $actualMilli, $actorId, $reason);
            }
            $delta = $actualMilli - (int) $stock->quantity_milli;

            return $this->move($cinemaId, $itemId, $delta, 'count', $eventKey, $actorId, $reason);
        }, 3);
    }

    /**
     * Deduct verified recipe materials in the same transaction as a paid order.
     * Products without a configured recipe remain untracked for legacy compatibility.
     *
     * @return array<int, array<int, array<string, int|string>>>
     */
    public function consumeForOrder(int $cinemaId, int $orderId, array $quantities, ?int $actorId): array
    {
        return DB::transaction(function () use ($cinemaId, $orderId, $quantities, $actorId) {
            foreach ($quantities as $quantity) {
                if (! is_numeric($quantity) || (int) $quantity < 1) {
                    throw ValidationException::withMessages(['quantity' => 'Số lượng sản phẩm không hợp lệ.']);
                }
            }
            if ($quantities === []) {
                return [];
            }
            $inventoryTables = array_map(fn (string $table) => Schema::hasTable($table), [
                'inventory_items', 'cinema_stocks', 'inventory_movements', 'food_recipe_ingredients',
            ]);
            if (! in_array(true, $inventoryTables, true)) {
                return [];
            }
            if (in_array(false, $inventoryTables, true)) {
                throw ValidationException::withMessages(['inventory' => 'Kho chưa được cập nhật đầy đủ; chưa thể kiểm tra tồn cho đơn này.']);
            }
            $products = FoodItem::whereIn('id', array_keys($quantities))
                ->orderBy('id')->lockForUpdate()->get();
            $recipes = FoodRecipeIngredient::with('inventoryItem')
                ->whereIn('food_item_id', array_keys($quantities))
                ->orderBy('food_item_id')->orderBy('inventory_item_id')
                ->lockForUpdate()->get();
            $recipeProductIds = $recipes->pluck('food_item_id')->unique()->all();
            foreach ($products as $product) {
                $hasRecipe = in_array($product->id, $recipeProductIds, true);
                if ($hasRecipe !== ($product->inventory_recipe_verified_at !== null)) {
                    throw ValidationException::withMessages([
                        'recipe' => 'Định lượng sản phẩm chưa được xác nhận hoặc chưa hoàn chỉnh.',
                    ]);
                }
            }
            $needs = [];
            $snapshots = [];
            foreach ($recipes as $recipe) {
                $perUnit = (int) $recipe->quantity_milli;
                $count = (int) $quantities[$recipe->food_item_id];
                if ($perUnit < 1 || $count > intdiv(PHP_INT_MAX, $perUnit)) {
                    throw ValidationException::withMessages(['quantity' => 'Định lượng nguyên liệu không hợp lệ.']);
                }
                $required = $perUnit * $count;
                $sku = (int) $recipe->inventory_item_id;
                if ($required > PHP_INT_MAX - ($needs[$sku] ?? 0)) {
                    throw ValidationException::withMessages(['quantity' => 'Định lượng nguyên liệu vượt giới hạn.']);
                }
                $needs[$sku] = ($needs[$sku] ?? 0) + $required;
                $snapshots[$recipe->food_item_id][] = [
                    'inventory_item_id' => $sku,
                    'name' => $recipe->inventoryItem->name,
                    'unit' => $recipe->inventoryItem->unit,
                    'quantity_milli' => $perUnit,
                    'total_milli' => $required,
                ];
            }
            ksort($needs);
            foreach ($needs as $sku => $required) {
                if (! CinemaStock::where('cinema_id', $cinemaId)
                    ->where('inventory_item_id', $sku)->exists()) {
                    throw ValidationException::withMessages([
                        'quantity' => 'Tồn đầu kỳ của nguyên liệu tại rạp này chưa được ghi nhận.',
                    ]);
                }
                $this->move($cinemaId, $sku, -$required, 'sale',
                    'sale-order-'.$orderId.'-item-'.$sku, $actorId,
                    'Xuất nguyên liệu cho đơn #'.$orderId);
            }

            return $snapshots;
        }, 3);
    }

    private function sameCountEvent(
        InventoryMovement $movement, int $cinemaId, int $itemId, int $actualMilli,
        ?int $actorId, string $reason
    ): InventoryMovement {
        if ($movement->type !== 'count'
            || (int) $movement->cinema_id !== $cinemaId
            || (int) $movement->inventory_item_id !== $itemId
            || (int) $movement->balance_after_milli !== $actualMilli
            || $movement->actor_id !== $actorId
            || $movement->reason !== $reason) {
            throw ValidationException::withMessages(['event_key' => 'Mã kiểm kê đã dùng cho giao dịch khác.']);
        }

        return $movement;
    }

    private function sameEvent(
        InventoryMovement $movement, int $cinemaId, int $itemId, int $deltaMilli,
        string $type, ?int $actorId, string $reason,
        ?string $purchaseTotalAmount = null, ?string $documentReference = null
    ): InventoryMovement {
        if ((int) $movement->cinema_id !== $cinemaId
            || (int) $movement->inventory_item_id !== $itemId
            || (int) $movement->delta_milli !== $deltaMilli
            || $movement->type !== $type
            || $movement->actor_id !== $actorId
            || $movement->reason !== $reason
            || $movement->purchase_total_amount !== $purchaseTotalAmount
            || $movement->document_reference !== $documentReference) {
            throw ValidationException::withMessages(['event_key' => 'Mã biến động kho đã dùng cho giao dịch khác.']);
        }

        return $movement;
    }
}
