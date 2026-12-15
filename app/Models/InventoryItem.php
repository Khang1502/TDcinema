<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    protected $fillable = ['name', 'unit', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}