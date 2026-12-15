<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketPriceRule extends Model
{
    protected $fillable = [
        'name', 'conditions', 'effect', 'amount', 'priority', 'stackable',
        'active', 'starts_at', 'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'amount' => 'decimal:2',
            'priority' => 'integer',
            'stackable' => 'boolean',
            'active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }
}
