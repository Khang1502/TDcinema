<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class FoodOrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'food_order_id',
        'food_item_id',
        'quantity',
        'fulfilled_quantity',
        'fulfilled_at',
        'price',
        'product_name',
        'components_snapshot',
        'recipe_snapshot',
        'unit_cost_price',
    ];

    protected function casts(): array
    {
        return ['fulfilled_quantity' => 'integer', 'fulfilled_at' => 'datetime', 'components_snapshot' => 'array', 'recipe_snapshot' => 'array', 'unit_cost_price' => 'decimal:2'];
    }

    public function remainingQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->fulfilled_quantity);
    }

    public function displayName(): string
    {
        if ($this->product_name) return $this->product_name;

        return $this->foodItem?->name
            ? $this->foodItem->name.' · tên menu hiện tại của đơn cũ'
            : 'Sản phẩm cũ không còn tên';
    }

    public function order()
    {
        return $this->belongsTo(FoodOrder::class, 'food_order_id');
    }

    public function foodItem()
    {
        return $this->belongsTo(FoodItem::class);
    }
}

