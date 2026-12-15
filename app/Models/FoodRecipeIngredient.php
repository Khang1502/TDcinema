<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FoodRecipeIngredient extends Model
{
    protected $fillable = ['food_item_id', 'inventory_item_id', 'quantity_milli'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer'];
    }

    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }
}