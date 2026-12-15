<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Support\ImageAsset;

class FoodItem extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_OUT_OF_STOCK = 'out_of_stock';
    public const STATUS_PAUSED = 'unavailable';
    public const SALE_STATUS_LABELS = [
        self::STATUS_AVAILABLE => 'Còn hàng',
        self::STATUS_OUT_OF_STOCK => 'Hết hàng',
        self::STATUS_PAUSED => 'Ngưng bán',
    ];

    public function saleStatus(?int $stockLimit = null): string
    {
        if ($this->status !== self::STATUS_AVAILABLE) {
            return $this->status;
        }

        return $stockLimit !== null && $stockLimit < 1 ? self::STATUS_OUT_OF_STOCK : self::STATUS_AVAILABLE;
    }

    protected $fillable = [
        'name',
        'description',
        'price',
        'image',
        'status',
        'is_hidden',
        'components',
    ];

    protected function casts(): array
    {
        return ['components' => 'array', 'is_hidden' => 'boolean', 'cost_price' => 'decimal:2', 'inventory_recipe_verified_at' => 'datetime'];
    }

    public function imageUrl(): ?string
    {
        return ImageAsset::exists($this->image) ? ImageAsset::url($this->image) : null;
    }

    public function orderItems()
    {
        return $this->hasMany(FoodOrderItem::class);
    }
}
