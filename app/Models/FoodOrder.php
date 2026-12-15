<?php

namespace App\Models;

use App\Support\MoneyAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class FoodOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'user_id',
        'sold_by',
        'sale_token',
        'fulfilled_at',
        'ticket_id',
        'total_price',
        'pickup_code',
        'status',
    ];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function receiptCode(): string
    {
        return $this->order?->receiptCode() ?: ($this->pickup_code ?: '#'.$this->id);
    }

    public function pickupQrCode(): string
    {
        return $this->order?->receiptCode() ?: ($this->pickup_code ?: (string) $this->id);
    }

    protected function casts(): array
    {
        return ['fulfilled_at' => 'datetime'];
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'sold_by')->withTrashed();
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function refundRequests()
    {
        return $this->hasMany(RefundRequest::class);
    }

    public function paymentAllocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function paidPayment()
    {
        return $this->hasOne(Payment::class)
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('status', 'paid'))
            ->where('status', 'paid');
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function items()
    {
        return $this->hasMany(FoodOrderItem::class);
    }

    public function fulfillments()
    {
        return $this->hasMany(FoodFulfillment::class);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereHas('payment', fn (Builder $payment) => $payment->where('status', 'paid'))
                ->orWhere(function (Builder $withoutOwnPayment) {
                    $withoutOwnPayment->whereDoesntHave('payment')
                        ->whereHas('ticket.payment', fn (Builder $payment) => $payment->where('status', 'paid'));
                });
            if (Schema::hasTable('payment_allocations')) {
                $query->orWhereHas('paymentAllocations.payment',
                    fn (Builder $payment) => $payment->where('status', 'paid'));
            }
        });
    }

    public function scopeReadyForPickup(Builder $query): Builder
    {
        return $query->where('status', 'completed')->whereNull('fulfilled_at')->paid();
    }

    public function isPaid(): bool
    {
        if (Schema::hasTable('payment_allocations')
            && $this->paymentAllocations()->whereHas('payment',
                fn (Builder $payment) => $payment->where('status', 'paid'))->exists()) {
            return true;
        }
        if ($this->payment !== null || $this->paidPayment !== null) {
            return $this->paidPayment !== null;
        }

        return $this->ticket?->paidPayment !== null;
    }

    public function isReadyForPickup(): bool
    {
        return $this->status === 'completed' && $this->fulfilled_at === null && $this->isPaid();
    }

    public function canPrintCounterReceipt(): bool
    {
        $paidPayment = $this->paidPayment;
        if (! $this->sold_by || $this->ticket_id || ! $this->order_id || $this->status !== 'completed'
            || ! $paidPayment || ! $this->order || $this->items->isEmpty()) {
            return false;
        }

        $subtotalCents = 0;
        foreach ($this->items as $item) {
            if (! $item->product_name || (int) $item->quantity < 1) {
                return false;
            }
            $subtotalCents += MoneyAmount::toCents((string) $item->price) * (int) $item->quantity;
        }
        $invoice = $this->order->invoices->first();
        $discountCents = $invoice
            ? MoneyAmount::toCents((string) ($invoice->membership_discount ?? 0))
                + (int) $invoice->promotion_discount_amount * 100
            : 0;
        $paidCents = MoneyAmount::toCents((string) $paidPayment->amount);

        return $subtotalCents - $discountCents === $paidCents
            && MoneyAmount::toCents((string) $this->total_price) === $paidCents
            && MoneyAmount::toCents((string) $this->order->total_amount) === $paidCents;
    }

    public function fulfilledQuantity(): int
    {
        return (int) $this->items->sum('fulfilled_quantity');
    }

    public function hasComponentDelivery(): bool
    {
        return $this->items->contains(fn (FoodOrderItem $item) => collect($item->components_snapshot ?? [])
            ->contains(fn (array $component) => (int) ($component['fulfilled'] ?? 0) > 0));
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function knownStandardCostCents(): ?int
    {
        if ($this->items->isEmpty()) {
            return null;
        }

        $total = 0;
        foreach ($this->items as $item) {
            if ($item->unit_cost_price === null || (int) $item->quantity < 1) {
                return null;
            }
            $unit = MoneyAmount::toCents((string) $item->unit_cost_price);
            if ($unit < 0 || $unit > intdiv(PHP_INT_MAX - $total, (int) $item->quantity)) {
                return null;
            }
            $total += $unit * (int) $item->quantity;
        }

        return $total;
    }
}
