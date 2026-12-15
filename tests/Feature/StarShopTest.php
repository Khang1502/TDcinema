<?php

namespace Tests\Feature;

use App\Models\FoodItem;
use App\Models\Cinema;
use App\Models\FoodRecipeIngredient;
use App\Models\InventoryItem;
use App\Services\InventoryService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StarShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_star_shop_displays_paused_products_but_does_not_offer_them_for_sale(): void
    {
        $available = FoodItem::create([
            'name' => 'Combo Star đặc biệt',
            'description' => 'Bắp rang và hai phần nước.',
            'price' => 129000,
            'status' => 'available',
        ]);
        $unavailable = FoodItem::create([
            'name' => 'Combo đã ngừng bán',
            'description' => 'Không còn phục vụ.',
            'price' => 99000,
            'status' => 'unavailable',
        ]);

        $this->get('/star-shop')
            ->assertOk()
            ->assertViewIs('frontend.star-shop')
            ->assertViewHas('products', fn ($products) => $products->contains($available) && $products->contains($unavailable))
            ->assertSee('Combo Star đặc biệt')
            ->assertSee('Combo đã ngừng bán')
            ->assertSee('Sản phẩm này đã tạm ngưng bán.')
            ->assertDontSee('Chọn phim để mua Combo đã ngừng bán');
    }

    public function test_admin_can_open_star_shop_from_the_customer_site(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get('/star-shop')
            ->assertOk()
            ->assertSee('Star Shop');
    }

    public function test_catalog_marks_a_tracked_product_unavailable_until_a_cinema_has_stock(): void
    {
        $cinema = Cinema::create(['name' => 'Rạp thử kho', 'address' => 'A', 'city' => 'HCM', 'status' => 'active']);
        $ingredient = InventoryItem::create(['name' => 'Ly thử kho', 'unit' => 'piece', 'active' => true]);
        $product = FoodItem::create(['name' => 'Combo thử tồn', 'price' => 25000, 'status' => 'available']);
        FoodRecipeIngredient::create(['food_item_id' => $product->id,
            'inventory_item_id' => $ingredient->id, 'quantity_milli' => 1000]);
        $product->forceFill(['inventory_recipe_verified_at' => now()])->save();

        $this->get('/star-shop')->assertOk()->assertSee('Sản phẩm này đã hết hàng.')
            ->assertDontSee('Chọn phim để mua Combo thử tồn');

        app(InventoryService::class)->setCount($cinema->id, $ingredient->id, 150000,
            'qa-star-shop-stock', null, 'Kiểm thử tồn');
        $this->get('/star-shop')->assertOk()->assertSee('Còn hàng')
            ->assertSee('Chọn phim để mua Combo thử tồn');
    }

    public function test_admin_can_hide_a_paused_product_and_show_it_again(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = FoodItem::create(['name' => 'Combo tạm ngưng', 'price' => 25000, 'status' => 'unavailable']);

        $this->actingAs($admin)->get(route('admin.food-orders.create'))->assertOk()
            ->assertSee('Combo tạm ngưng')->assertSee('Ẩn sản phẩm');
        $this->get(route('admin.food-orders.index'))->assertOk()
            ->assertSee('Trạng thái bán sản phẩm')->assertSee('Quản lý sản phẩm')->assertSee('Combo tạm ngưng');
        $this->patch(route('admin.foods.visibility', $product))->assertRedirect();
        $this->assertTrue($product->fresh()->is_hidden);
        $this->get('/star-shop')->assertDontSee('Combo tạm ngưng');
        $this->get(route('admin.tickets.create'))->assertDontSee('Combo tạm ngưng');
        $this->get(route('admin.food-orders.create'))->assertSee('Combo tạm ngưng')->assertSee('Hiện sản phẩm');

        $this->patch(route('admin.foods.visibility', $product))->assertRedirect();
        $this->assertFalse($product->fresh()->is_hidden);
        $this->get('/star-shop')->assertSee('Combo tạm ngưng');
    }

    public function test_status_changes_affect_customer_and_counter_catalogs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Cinema::create(['name' => 'Rạp bán combo', 'address' => 'A', 'city' => 'HCM', 'status' => 'active']);
        $product = FoodItem::create(['name' => 'Combo đổi trạng thái', 'price' => 25000, 'status' => 'available']);

        $this->actingAs($admin)->patch(route('admin.foods.status', $product), ['status' => 'out_of_stock'])
            ->assertRedirect();
        $this->assertSame('out_of_stock', $product->fresh()->status);
        $this->get('/star-shop')->assertSee('Sản phẩm này đã hết hàng.')
            ->assertDontSee('Chọn phim để mua Combo đổi trạng thái');
        $this->get(route('admin.food-orders.create'))->assertSee('Sản phẩm này đã hết hàng.')
            ->assertSee('max="0" disabled', false);

        $this->patch(route('admin.foods.status', $product), ['status' => 'unavailable'])->assertRedirect();
        $this->get('/star-shop')->assertSee('Sản phẩm này đã tạm ngưng bán.');
        $this->get(route('admin.food-orders.create'))->assertSee('Ẩn sản phẩm');

        $this->patch(route('admin.foods.visibility', $product))->assertRedirect();
        $this->patch(route('admin.foods.status', $product), ['status' => 'available'])->assertRedirect();
        $this->assertFalse($product->fresh()->is_hidden);
        $this->get('/star-shop')->assertSee('Chọn phim để mua Combo đổi trạng thái');
    }

    public function test_customer_navigation_links_to_star_shop(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('href="'.route('star-shop').'"', false);
    }
}
