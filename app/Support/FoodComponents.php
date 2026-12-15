<?php

namespace App\Support;

use App\Models\FoodItem;

class FoodComponents
{
    public static function snapshot(FoodItem $product): ?array
    {
        if (! $product->components) {
            return null;
        }

        return collect($product->components)->map(fn ($component) => [
            'name' => $component['name'],
            'quantity' => (int) $component['quantity'],
            'fulfilled' => 0,
        ])->all();
    }

    public static function completedBundles(array $components, int $ordered): int
    {
        if ($components === []) return 0;

        return min($ordered, min(array_map(fn ($component) => intdiv(
            (int) ($component['fulfilled'] ?? 0), max(1, (int) $component['quantity'])
        ), $components)));
    }

    public static function allDelivered(array $components, int $ordered): bool
    {
        return collect($components)->every(fn ($component) => (int) ($component['fulfilled'] ?? 0)
            >= $ordered * (int) $component['quantity']);
    }
}
