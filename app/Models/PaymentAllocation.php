<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class PaymentAllocation extends Model
{
    protected $fillable = ['payment_id', 'ticket_id', 'food_order_id', 'amount',
        'allocated_by', 'evidence_reference', 'evidence_note', 'allocated_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'allocated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payment allocations are immutable.'));
        static::deleting(fn () => throw new LogicException('Payment allocations are immutable.'));
    }

    public function payment() { return $this->belongsTo(Payment::class); }
    public function ticket() { return $this->belongsTo(Ticket::class); }
    public function foodOrder() { return $this->belongsTo(FoodOrder::class); }
    public function allocator() { return $this->belongsTo(User::class, 'allocated_by')->withTrashed(); }
}
