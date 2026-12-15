<?php

namespace Tests\Feature;

use App\Models\FoodItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoodComponentCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_define_combo_components_and_invalid_lines_do_not_change_catalog(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post(route('admin.foods.store'), [
            'name' => 'Combo gia đình', 'price' => 100000, 'status' => 'available',
            'components_text' => "1|Bắp lớn\n2|Nước ngọt",
        ])->assertSessionHasNoErrors();

        $combo = FoodItem::firstOrFail();
        $this->assertSame([['name' => 'Bắp lớn', 'quantity' => 1],
            ['name' => 'Nước ngọt', 'quantity' => 2]], $combo->components);
        $this->get(route('admin.foods.edit', $combo))->assertOk()->assertSee('1|Bắp lớn');

        $this->put(route('admin.foods.update', $combo), [
            'name' => 'Combo gia đình mới', 'price' => 110000, 'status' => 'available',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Combo gia đình mới', $combo->fresh()->name);
        $this->assertSame('Nước ngọt', $combo->fresh()->components[1]['name']);

        $this->put(route('admin.foods.update', $combo), [
            'name' => 'Combo gia đình', 'price' => 100000, 'status' => 'available',
            'components_text' => "1|Bắp lớn\n2|bắp lớn",
        ])->assertSessionHasErrors('components_text');
        $this->assertSame('Nước ngọt', $combo->fresh()->components[1]['name']);
    }
}
