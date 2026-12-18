<?php

namespace App\Models;

use App\Support\MoneyAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class CashierShift extends Model
{
    protected $fillable = ['cashier_id', 'cinema_id', 'shift_assignment_id', 'closed_by', 'opening_cash', 'expected_cash',
        'closing_cash', 'variance', 'explanation', 'opened_at', 'closed_at'];

    protected function casts(): array
    {
        return ['opening_cash' => 'decimal:2', 'expected_cash' => 'decimal:2',
            'closing_cash' => 'decimal:2', 'variance' => 'decimal:2',
            'opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $shift) => $shift->active_claim = $shift->closed_at ? null : 1);
    }

    public function cashier() { return $this->belongsTo(User::class, 'cashier_id')->withTrashed(); }
    public function assignment() { return $this->belongsTo(CashierShiftAssignment::class, 'shift_assignment_id'); }
    public function cinema() { return $this->belongsTo(Cinema::class); }
    public function closer() { return $this->belongsTo(User::class, 'closed_by')->withTrashed(); }
    public function orders() { return $this->hasMany(Order::class); }
    public function refunds() { return $this->hasMany(RefundRequest::class); }

    public function expectedCash(): float
    {
        return (float) MoneyAmount::fromCents($this->expectedCashCents());
    }

    public function expectedCashCents(): int
    {
        return MoneyAmount::toCents((string) $this->opening_cash)
            + $this->cashReceiptsCents() - $this->cashRefundsCents();
    }

    public function cashReceiptsCents(): int
    {
        return $this->paidCents('cash');
    }

    public function transferReceiptsCents(): int
    {
        return $this->paidCents('bank_transfer');
    }

    public function cashRefundsCents(): int
    {
        return $this->settledRefundCents('cash');
    }

    public function transferRefundsCents(): int
    {
        return $this->settledRefundCents('bank_transfer');
    }

    public function unverifiedRefundCount(): int
    {
        $refunds = $this->refunds()->where('status', 'succeeded');
        if (! Schema::hasColumns('refund_requests', ['settled_at', 'settled_by', 'settlement_reference'])) {
            return $refunds->count();
        }

        return $refunds->where(function ($query) {
            $query->whereNull('settled_at')->orWhereNull('settled_by')
                ->orWhereNull('settlement_reference')->orWhere('settlement_reference', '');
        })->count();
    }

    private function paidCents(string $method): int
    {
        $cents = 0;
        $payments = Payment::whereIn('order_id', $this->orders()->select('id'))
            ->where('method', $method)->where('status', 'paid')
            ->select('id', 'amount')->lazyById(500);
        foreach ($payments as $payment) {
            $cents += MoneyAmount::toCents((string) $payment->amount);
        }

        return $cents;
    }

    private function settledRefundCents(string $method): int
    {
        $cents = 0;
        $refunds = $this->refunds()->settled()
            ->whereHas('payment', fn ($payment) => $payment->where('method', $method)->where('status', 'paid'))
            ->select('id', 'amount')->lazyById(500);
        foreach ($refunds as $refund) {
            $cents += MoneyAmount::toCents((string) $refund->amount);
        }

        return $cents;
    }
}
