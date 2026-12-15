<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Schema;

class Ticket extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (self $ticket): void {
            $ticket->active_claim = $ticket->status === 'cancelled' ? null : 1;
        });
    }

    public const EXPIRED_REASON = 'Vé quá hạn';

    protected $fillable = [
        'order_id',
        'user_id',
        'sold_by',
        'sales_channel',
        'showtime_id',
        'seat_id',
        'price',
        'pricing_snapshot',
        'qr_code',
        'status',
        'cancellation_reason',
        'booked_at',
    ];

    protected $dates = [
        'booked_at',
    ];

    protected function casts(): array
    {
        return ['pricing_snapshot' => 'array'];
    }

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
        return $this->order?->receiptCode() ?: ($this->qr_code ?: 'TICKET-'.$this->id);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'sold_by')->withTrashed();
    }

    public function showtime()
    {
        return $this->belongsTo(Showtime::class);
    }

    public function seat()
    {
        return $this->belongsTo(Seat::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function paidPayment()
    {
        return $this->hasOne(Payment::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('status', 'paid'))
            ->where('status', 'paid');
    }

    public function paymentAllocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function paidCapture(): ?Payment
    {
        if (Schema::hasTable('payment_allocations')) {
            $allocations = $this->relationLoaded('paymentAllocations')
                ? $this->paymentAllocations
                : $this->paymentAllocations()->with('payment')->get();
            $allocated = $allocations->first(fn ($allocation) => $allocation->payment?->status === 'paid');
            if ($allocated) return $allocated->payment;
        }

        return $this->paidPayment;
    }

    public function paidAmount(): ?float
    {
        $capture = $this->paidCapture();
        if (! $capture) return null;
        if (Schema::hasTable('payment_allocations')) {
            $allocations = $this->relationLoaded('paymentAllocations')
                ? $this->paymentAllocations
                : $this->paymentAllocations()->get();
            $allocation = $allocations->firstWhere('payment_id', $capture->id);
            if ($allocation) return (float) $allocation->amount;
        }

        return (float) $capture->amount;
    }

    public function scopeWherePaidCapture($query)
    {
        return $query->where(function ($paid) {
            $paid->whereHas('payment', fn ($payment) => $payment->where('status', 'paid'));
            if (Schema::hasTable('payment_allocations')) {
                $paid->orWhereHas('paymentAllocations.payment',
                    fn ($payment) => $payment->where('status', 'paid'));
            }
        });
    }

    public function scopeWhereNoPaidCapture($query)
    {
        return $query->whereDoesntHave('payment', fn ($payment) => $payment->where('status', 'paid'))
            ->when(Schema::hasTable('payment_allocations'), fn ($unpaid) => $unpaid->whereDoesntHave(
                'paymentAllocations.payment', fn ($payment) => $payment->where('status', 'paid')));
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }

    public function foodOrders()
    {
        return $this->hasMany(FoodOrder::class);
    }

    public function checkin()
    {
        return $this->hasOne(TicketCheckin::class);
    }

    public function refundRequests()
    {
        return $this->hasMany(RefundRequest::class);
    }
}
