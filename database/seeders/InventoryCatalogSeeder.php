<?php

namespace Database\Seeders;

use App\Models\FoodItem;
use App\Models\InventoryItem;
use Illuminate\Database\Seeder;

class InventoryCatalogSeeder extends Seeder
{
    /**
     * Component level catalog taken from the current menu descriptions.
     * Capybara accessories: https://www.galaxycine.vn/product/capybara/
     * These are stock keeping units, not approved recipe quantities.
     */
    private const BY_PRODUCT = [
        'Combo Bắp Nước Lớn' => ['Bắp rang bơ lớn', 'Nước ngọt'],
        'Zootopia Set' => ['Ly phim Zootopia', 'Bắp ngọt', 'Nước ngọt'],
        'Zootopia Set Extra Premium' => ['Ly phim Zootopia', 'Bắp ngọt', 'Nước ngọt', 'Phần Extra Premium Zootopia'],
        'Jujutsu Kaisen Bobblehead Set Extra' => ['Blindbox Jujutsu Kaisen', 'Nước ngọt size L', 'Bắp ngọt', 'Snack tự chọn'],
        'Jujutsu Kaisen Bobblehead Set' => ['Blindbox Jujutsu Kaisen', 'Nước ngọt size L', 'Bắp ngọt'],
        'Capybara Set' => ['Ly nước Capybara', 'Bộ Topper Capybara (4 món)', 'Balo ếch xanh',
            'Dây đeo Capybara', 'Ống hút Capybara', 'Bắp ngọt', 'Nước ngọt size L'],
        'Combo 2 Big' => ['Bắp rang bơ lớn', 'Pepsi cỡ lớn'],
        'Combo 2 Big Extra' => ['Bắp rang bơ lớn', 'Pepsi cỡ lớn', 'Snack tự chọn'],
        'Combo Friends 1 Big' => ['Bắp rang bơ', 'Pepsi', 'Snack tự chọn'],
        'Combo Friends 2 Big' => ['Bắp rang bơ', 'Pepsi', 'Snack tự chọn'],
        'Combo 1 Big' => ['Bắp rang bơ', 'Pepsi'],
        'Combo 1 Big Extra' => ['Bắp rang bơ', 'Pepsi', 'Snack tự chọn'],
        'Combo D&D Dice Tower Promotion 199K' => ['Ly D&D Dice Tower'],
        'Combo Optimus Prime 1 - Promotion 199' => ['Mô hình OP Head', 'Nước ngọt size L', 'Hộp bắp'],
    ];

    public function run(): void
    {
        $availableProducts = FoodItem::query()
            ->whereIn('name', array_keys(self::BY_PRODUCT))
            ->pluck('name')
            ->all();

        foreach (self::BY_PRODUCT as $product => $components) {
            if (! in_array($product, $availableProducts, true)) {
                continue;
            }

            foreach ($components as $name) {
                InventoryItem::firstOrCreate(['name' => $name], [
                    'unit' => 'piece',
                    'active' => true,
                ]);
            }
        }
    }
}
