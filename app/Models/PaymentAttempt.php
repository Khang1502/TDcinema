<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAttempt extends Model
{
    protected $fillable = [
        'reference', 'idempotency_key', 'user_id', 'showtime_id', 'order_id',
        'method', 'hold_token', 'seat_codes', 'combo_items', 'promotion_code',
        'amount_vnd', 'currency', 'status', 'provider_transaction_id', 'resolution_reason',
        'expires_at', 'resolved_at', 'query_attempts', 'last_query_at',
        'last_query_response_code',
    ];

    protected function casts(): array
    {
        return [
            'seat_codes' => 'array', 'combo_items' => 'array',
            'amount_vnd' => 'integer', 'expires_at' => 'datetime',
            'resolved_at' => 'datetime', 'query_attempts' => 'integer',
            'last_query_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(Showtime::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
