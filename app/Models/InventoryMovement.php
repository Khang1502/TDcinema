<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryMovement extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Stock movements are immutable.'));
        static::deleting(fn () => throw new \LogicException('Stock movements are immutable.'));
    }

    protected $fillable = [
        'cinema_id', 'inventory_item_id', 'actor_id', 'event_key', 'type',
        'delta_milli', 'balance_after_milli', 'reason', 'created_at',
        'purchase_total_amount', 'document_reference',
    ];

    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected function casts(): array
    {
        return [
            'delta_milli' => 'integer', 'balance_after_milli' => 'integer',
            'created_at' => 'datetime',
            'purchase_total_amount' => 'decimal:2',
        ];
    }
}
