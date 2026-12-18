<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FoodFulfillment extends Model
{
    protected $fillable = [
        'order_id', 'food_order_id', 'food_order_item_id', 'fulfilled_by',
        'cinema_id', 'quantity', 'mode', 'fulfilled_at', 'component_index', 'component_name',
    ];

    protected $casts = ['quantity' => 'integer', 'fulfilled_at' => 'datetime'];

    public function actor()
    {
        return $this->belongsTo(User::class, 'fulfilled_by')->withTrashed();
    }

    public function item()
    {
        return $this->belongsTo(FoodOrderItem::class, 'food_order_item_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
