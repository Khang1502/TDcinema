<?php

namespace Tests\Feature;

use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Services\InventoryService;
use Database\Seeders\InventoryCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_follows_existing_food_products_without_creating_stock_or_verified_recipes(): void
    {
        $combo = FoodItem::create([
            'name' => 'Combo 2 Big Extra', 'price' => 100000, 'status' => 'available',
        ]);
        FoodItem::create([
            'name' => 'Jujutsu Kaisen Bobblehead Set', 'price' => 150000, 'status' => 'available',
        ]);

        $this->seed(InventoryCatalogSeeder::class);

        $this->assertEqualsCanonicalizing([
            'Bắp rang bơ lớn', 'Pepsi cỡ lớn', 'Snack tự chọn',
            'Blindbox Jujutsu Kaisen', 'Nước ngọt size L', 'Bắp ngọt',
        ], InventoryItem::orderBy('name')->pluck('name')->all());
        $this->assertSame(0, CinemaStock::count());
        $this->assertSame(0, FoodRecipeIngredient::count());
        $this->assertSame(0, FoodItem::whereNotNull('inventory_recipe_verified_at')->count());
        $this->assertSame([], app(InventoryService::class)->consumeForOrder(1, 1, [$combo->id => 1], null));

        $this->seed(InventoryCatalogSeeder::class);
        $this->assertSame(6, InventoryItem::count());
    }
}
