<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class RefundRequest extends Model
{
    protected $fillable = [
        'order_id', 'ticket_id', 'food_order_id', 'payment_id', 'cinema_id', 'cashier_shift_id', 'requested_by', 'approved_by',
        'amount', 'status', 'reason', 'cause', 'approved_at', 'settled_at', 'settled_by',
        'settlement_reference', 'points_reversed', 'tier_points_reversed', 'spent_reversed', 'points_restored',
        'rejected_by', 'rejected_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'spent_reversed' => 'decimal:2',
            'points_reversed' => 'integer', 'tier_points_reversed' => 'integer', 'points_restored' => 'integer',
            'approved_at' => 'datetime', 'settled_at' => 'datetime', 'rejected_at' => 'datetime'];
    }

    public function scopeSettled(Builder $query): Builder
    {
        if (! Schema::hasColumns('refund_requests', ['settled_at', 'settled_by', 'settlement_reference'])) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('status', 'succeeded')->whereNotNull('settled_at')
            ->whereNotNull('settled_by')->whereNotNull('settlement_reference')
            ->where('settlement_reference', '<>', '');
    }

    public function hasSettlementEvidence(): bool
    {
        return $this->status === 'succeeded' && $this->settled_at !== null
            && $this->settled_by !== null && trim((string) $this->settlement_reference) !== '';
    }

    public function referenceCode(): string
    {
        return 'TD-REF-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function ticket() { return $this->belongsTo(Ticket::class); }
    public function foodOrder() { return $this->belongsTo(FoodOrder::class); }
    public function payment() { return $this->belongsTo(Payment::class); }
    public function order() { return $this->belongsTo(Order::class); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by')->withTrashed(); }
    public function cinema() { return $this->belongsTo(Cinema::class); }
    public function approver() { return $this->belongsTo(User::class, 'approved_by')->withTrashed(); }
    public function rejecter() { return $this->belongsTo(User::class, 'rejected_by')->withTrashed(); }
    public function settler() { return $this->belongsTo(User::class, 'settled_by')->withTrashed(); }
}
