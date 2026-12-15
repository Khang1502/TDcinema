<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CinemaStock extends Model
{
    protected $fillable = ['cinema_id', 'inventory_item_id', 'quantity_milli', 'low_stock_threshold_milli'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'low_stock_threshold_milli' => 'integer'];
    }
}
