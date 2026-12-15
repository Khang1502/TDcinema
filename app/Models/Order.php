<?php

namespace App\Models;

use App\Support\OrderPublicCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'idempotency_key', 'user_id', 'sold_by', 'cinema_id', 'cashier_shift_id',
        'source', 'status', 'total_amount', 'cash_received', 'cash_change', 'paid_at',
        'legacy_ticket_code', 'legacy_food_code',
    ];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'total_amount' => 'decimal:2',
            'cash_received' => 'decimal:2', 'cash_change' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            $order->qr_token = 'TD-'.bin2hex(random_bytes(24));
            do {
                $order->public_code = OrderPublicCode::generate();
            } while (self::where('public_code', $order->public_code)->exists());
        });
    }

    public function receiptCode(): string
    {
        return $this->public_code ?: $this->qr_token;
    }

    public function publicReceiptCode(): ?string
    {
        $code = $this->public_code;

        return is_string($code) && OrderPublicCode::compactLookup($code) !== null
            ? $code : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by')->withTrashed();
    }

    public function cinema(): BelongsTo
    {
        return $this->belongsTo(Cinema::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function foodOrders(): HasMany
    {
        return $this->hasMany(FoodOrder::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
