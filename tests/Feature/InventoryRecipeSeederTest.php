<?php

namespace Tests\Feature;

use App\Models\CinemaStock;
use App\Models\FoodItem;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use Database\Seeders\InventoryCatalogSeeder;
use Database\Seeders\CapybaraRecipeCorrectionSeeder;
use Database\Seeders\InventoryRecipeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryRecipeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_menu_recipes_get_only_the_explicit_component_counts_and_are_idempotent(): void
    {
        $names = [
            'Combo Bắp Nước Lớn', 'Zootopia Set', 'Zootopia Set Extra Premium',
            'Jujutsu Kaisen Bobblehead Set Extra', 'Jujutsu Kaisen Bobblehead Set',
            'Capybara Set', 'Combo 2 Big', 'Combo 2 Big Extra',
            'Combo Friends 1 Big', 'Combo Friends 2 Big', 'Combo 1 Big',
            'Combo 1 Big Extra', 'Combo D&D Dice Tower Promotion 199K',
            'Combo Optimus Prime 1 - Promotion 199',
        ];
        foreach ($names as $name) {
            FoodItem::create(['name' => $name, 'price' => 100000, 'status' => 'available']);
        }

        $this->seed(InventoryCatalogSeeder::class);
        $this->seed(InventoryRecipeSeeder::class);

        $this->assertSame(14, FoodItem::whereNotNull('inventory_recipe_verified_at')->count());
        $this->assertSame(43, FoodRecipeIngredient::count());
        $friends = FoodItem::where('name', 'Combo Friends 2 Big')->firstOrFail();
        foreach (['Bắp rang bơ' => 2000, 'Pepsi' => 4000, 'Snack tự chọn' => 2000] as $name => $quantity) {
            $this->assertDatabaseHas('food_recipe_ingredients', [
                'food_item_id' => $friends->id,
                'inventory_item_id' => InventoryItem::where('name', $name)->firstOrFail()->id,
                'quantity_milli' => $quantity,
            ]);
        }
        $this->assertSame(0, CinemaStock::count());
        $this->assertSame(0, InventoryMovement::count());

        $capybara = FoodItem::where('name', 'Capybara Set')->firstOrFail();
        foreach (['Ly nước Capybara', 'Bộ Topper Capybara (4 món)', 'Balo ếch xanh',
            'Dây đeo Capybara', 'Ống hút Capybara'] as $name) {
            $this->assertDatabaseHas('food_recipe_ingredients', [
                'food_item_id' => $capybara->id,
                'inventory_item_id' => InventoryItem::where('name', $name)->firstOrFail()->id,
                'quantity_milli' => 1000,
            ]);
        }

        $this->seed(InventoryRecipeSeeder::class);
        $this->assertSame(43, FoodRecipeIngredient::count());
    }

    public function test_capybara_correction_adds_missing_merchandise_to_the_known_two_item_recipe_once(): void
    {
        $food = FoodItem::create(['name' => 'Capybara Set', 'price' => 350000,
            'status' => 'available']);
        $popcorn = InventoryItem::create(['name' => 'Bắp ngọt', 'unit' => 'piece', 'active' => true]);
        $drink = InventoryItem::create(['name' => 'Nước ngọt size L', 'unit' => 'piece', 'active' => true]);
        FoodRecipeIngredient::create(['food_item_id' => $food->id,
            'inventory_item_id' => $popcorn->id, 'quantity_milli' => 1000]);
        FoodRecipeIngredient::create(['food_item_id' => $food->id,
            'inventory_item_id' => $drink->id, 'quantity_milli' => 1000]);
        $food->forceFill(['inventory_recipe_verified_at' => now()])->save();

        $this->seed(InventoryCatalogSeeder::class);
        $this->seed(CapybaraRecipeCorrectionSeeder::class);
        $this->seed(CapybaraRecipeCorrectionSeeder::class);

        $this->assertSame(7, FoodRecipeIngredient::where('food_item_id', $food->id)->count());
        $this->assertSame(0, CinemaStock::count());
    }

    public function test_missing_catalog_component_prevents_any_partial_recipe_write(): void
    {
        FoodItem::create(['name' => 'Combo 2 Big', 'price' => 100000, 'status' => 'available']);
        InventoryItem::create(['name' => 'Bắp rang bơ lớn', 'unit' => 'piece', 'active' => true]);

        try {
            $this->seed(InventoryRecipeSeeder::class);
            $this->fail('A missing component must abort recipe setup.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Pepsi cỡ lớn', $exception->getMessage());
        }
        $this->assertSame(0, FoodRecipeIngredient::count());
        $this->assertSame(0, FoodItem::whereNotNull('inventory_recipe_verified_at')->count());
    }
}
