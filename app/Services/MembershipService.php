<?php

namespace App\Services;

use App\Models\{Invoice, MembershipLevel, MembershipSetting, MembershipTransaction, Order, Promotion, RefundRequest, Ticket, User};
use App\Support\MoneyAmount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MembershipService
{
    private ?Collection $levels = null;
    private ?MembershipSetting $settings = null;
    private ?bool $tierColumnsReady = null;

    public function levels(): Collection { return $this->levels ??= MembershipLevel::active()->get(); }
    public function settings(): MembershipSetting { return $this->settings ??= MembershipSetting::current(); }
    public function refresh(): void { $this->levels = null; $this->settings = null; $this->tierColumnsReady = null; }
    public function levelFor(int $points): ?MembershipLevel { return $this->levels()->last(fn ($level) => $level->min_points <= max(0, $points)); }

    public function summary(User $user): array
    {
        $points = max(0, (int) $user->points);
        $tierPoints = $user->tierScore();
        $level = $this->levelFor($tierPoints);
        $next = $this->levels()->first(fn ($item) => $item->min_points > $tierPoints);
        $floor = $level?->min_points ?? 0;
        $progress = $next ? min(100, max(0, ($tierPoints - $floor) / max(1, $next->min_points - $floor) * 100)) : 100;
        return compact('points','level','next','progress') + [
            'tier_points' => $tierPoints,
            'eligible_spend_cents' => max(0, MoneyAmount::toCents((string) ($user->total_spent ?? '0.00'))),
            'remaining' => $next ? max(0, $next->min_points - $tierPoints) : 0,
        ];
    }

    public function pageData(?User $user): array
    {
        return ['settings'=>$this->settings(),'levels'=>$this->levels(),'summary'=>$user ? $this->summary($user) : null,
            'paidBookingCount'=>$user ? $this->paidBookingCount($user) : null,
            'memberGifts'=>Promotion::available()->where('is_member_gift',true)->orderBy('min_member_points')->orderBy('sort_order')->get(),
            'transactions'=>$user ? MembershipTransaction::where('user_id',$user->id)->latest('id')->paginate(8)->withQueryString() : null];
    }

    public function paidBookingCount(User $user): int
    {
        $hasAllocations = Schema::hasTable('payment_allocations');
        $paidTickets = Ticket::query()->where('user_id', $user->id)
            ->where(function ($query) use ($hasAllocations) {
                $query->whereHas('payment', fn ($payment) => $payment->whereIn('status', ['paid', 'refunded']));
                if ($hasAllocations) {
                    $query->orWhereHas('paymentAllocations.payment',
                        fn ($payment) => $payment->whereIn('status', ['paid', 'refunded']));
                }
            });

        return (clone $paidTickets)->whereNotNull('order_id')->distinct()->count('order_id')
            + (clone $paidTickets)->whereNull('order_id')->count();
    }

    public function discount(User $user, float $total): int
    {
        if ($user->role !== 'customer' || ! $this->settings()->is_enabled) return 0;
        return (int) round(max(0, $total) * min(100, max(0, $this->levelFor($user->tierScore())?->discount_percent ?? 0)) / 100);
    }

    /** @return array{points:int, discount:int, amount_due:int} */
    public function redemptionQuote(User $user, int $points, int $amountDue): array
    {
        if ($points < 0 || $amountDue < 0 || $user->role !== 'customer') {
            throw ValidationException::withMessages(['redeem_points' => 'Số Stars muốn đổi không hợp lệ.']);
        }
        if ($points === 0) {
            return ['points' => 0, 'discount' => 0, 'amount_due' => $amountDue];
        }
        $settings = $this->settings();
        if (! $settings->is_enabled || ! $settings->redemption_enabled) {
            throw ValidationException::withMessages(['redeem_points' => 'Tính năng đổi Stars đang tạm dừng.']);
        }
        $value = max(1, (int) $settings->redeem_value_vnd);
        // Keep at least one đồng payable so a real transaction and refund trail exist.
        $maximum = min(max(0, (int) $user->points), intdiv(max(0, $amountDue - 1), $value));
        if ($points > $maximum) {
            throw ValidationException::withMessages(['redeem_points' => 'Số Stars vượt số dư hoặc giá trị đơn có thể giảm.']);
        }

        return ['points' => $points, 'discount' => $points * $value,
            'amount_due' => $amountDue - $points * $value];
    }

    public function redeem(User $user, int $points, Order $order): void
    {
        if ($points === 0) return;
        $member = User::whereKey($user->id)->where('role', 'customer')->lockForUpdate()->firstOrFail();
        $this->redemptionQuote($member, $points,
            (int) round((float) $order->total_amount + $points * (int) $this->settings()->redeem_value_vnd));
        $balance = (int) $member->points - $points;
        $member->forceFill(['points' => $balance])->save();
        MembershipTransaction::create(['user_id' => $member->id, 'points' => -$points,
            'balance_after' => $balance, 'description' => 'Đổi Stars cho đơn #'.$order->id]);
    }

    public function award(Invoice $invoice): int
    {
        if (! $this->settings()->is_enabled) return 0;
        return DB::transaction(function () use ($invoice) {
            $tierReady = $this->tierColumnsReady();
            $user = User::whereKey($invoice->user_id)->lockForUpdate()->first();
            if (! $user || $user->role !== 'customer' || MembershipTransaction::where('invoice_id', $invoice->id)->exists()) return 0;
            $earnUnit = max(1, (int) $this->settings()->earn_unit);
            $grossEarned = intdiv(max(0, MoneyAmount::toCents((string) $invoice->total_amount)),
                $earnUnit * 100);
            $debtPaid = min((int) $user->points_debt, $grossEarned);
            $balance = min(4294967295, (int) $user->points + $grossEarned - $debtPaid);
            $credited = $balance - (int) $user->points;
            $tierBefore = (int) ($user->tier_points ?? $user->points);
            $tierAfter = $tierReady ? min(4294967295, $tierBefore + $grossEarned) : $balance;
            $tierEarned = $tierAfter - $tierBefore;
            $spentCents = max(0, MoneyAmount::toCents((string) $user->total_spent))
                + max(0, MoneyAmount::toCents((string) $invoice->total_amount));
            $changes = ['points'=>$balance,
                'points_debt'=>(int)$user->points_debt-$debtPaid,
                'membership_level_id'=>$this->levelFor(max(0, $tierAfter))?->id,
                'total_spent'=>MoneyAmount::fromCents($spentCents)];
            if ($tierReady) $changes['tier_points'] = $tierAfter;
            $user->forceFill($changes)->save();
            MembershipTransaction::create(['user_id'=>$user->id,'invoice_id'=>$invoice->id,'points'=>$credited,'balance_after'=>$balance,
                'description'=>'Tích Stars từ đơn '.$invoice->invoice_code.($debtPaid ? " · bù {$debtPaid} Stars đã hoàn" : '')]);
            $invoiceChanges = ['points_earned'=>$credited+$debtPaid];
            if ($tierReady) {
                $invoiceChanges['tier_points_earned'] = $tierEarned;
                $invoiceChanges['membership_earn_unit'] = $earnUnit;
            }
            $invoice->update($invoiceChanges);
            return $credited;
        });
    }

    public function reverseForRefund(RefundRequest $refund, User $actor): void
    {
        $tierReady = $this->tierColumnsReady();
        $ticket = $refund->ticket;
        $invoice = $refund->order_id
            ? Invoice::where('order_id', $refund->order_id)->first()
            : ($ticket ? Invoice::where('ticket_id', $ticket->id)->first() : null);
        if (! $invoice || ! $invoice->user_id || MembershipTransaction::where('refund_request_id', $refund->id)->exists()) return;

        $user = User::whereKey($invoice->user_id)->lockForUpdate()->first();
        if (! $user || $user->role !== 'customer') return;
        $refunds = RefundRequest::whereIn('status', ['approved', 'succeeded']);
        $refund->order_id ? $refunds->where('order_id', $refund->order_id) : $refunds->where('ticket_id', $ticket->id);
        $invoiceCents = max(0, MoneyAmount::toCents((string) $invoice->total_amount));
        $totalRefundedCents = min($invoiceCents, (clone $refunds)->pluck('amount')
            ->reduce(fn (int $sum, $amount) => $sum + MoneyAmount::toCents((string) $amount), 0));
        $alreadyReversed = (int) (clone $refunds)->whereKeyNot($refund->id)->sum('points_reversed');
        $earnUnit = max(1, (int) ($invoice->membership_earn_unit ?: $this->settings()->earn_unit));
        $targetEarned = intdiv(max(0, $invoiceCents - $totalRefundedCents), $earnUnit * 100);
        $tierEarned = $tierReady ? (int) ($invoice->tier_points_earned ?? $invoice->points_earned) : 0;
        $alreadyTierReversed = $tierReady
            ? (int) (clone $refunds)->whereKeyNot($refund->id)->sum('tier_points_reversed') : 0;
        $tierReversal = $tierReady
            ? max(0, $tierEarned - min($tierEarned, $targetEarned) - $alreadyTierReversed) : 0;
        $targetEarned = min((int) $invoice->points_earned, $targetEarned);
        $reversal = max(0, (int) $invoice->points_earned - $targetEarned - $alreadyReversed);
        $redeemed = (int) ($invoice->points_redeemed ?? 0);
        $alreadyRestored = (int) (clone $refunds)->whereKeyNot($refund->id)->sum('points_restored');
        $targetRestored = $invoiceCents > 0
            ? min($redeemed, intdiv($redeemed * $totalRefundedCents, $invoiceCents)) : 0;
        $restored = max(0, $targetRestored - $alreadyRestored);
        $available = (int) $user->points + $restored;
        $deducted = min($available, $reversal);
        $balance = $available - $deducted;
        $tierBalance = $tierReady
            ? (int) ($user->tier_points ?? $user->points) - $tierReversal : $balance;
        $spentReversedCents = min(max(0, MoneyAmount::toCents((string) $user->total_spent)),
            max(0, MoneyAmount::toCents((string) $refund->amount)));
        $changes = ['points'=>$balance,
            'points_debt'=>(int)$user->points_debt+$reversal-$deducted,
            'membership_level_id'=>$this->levelFor(max(0, $tierBalance))?->id,
            'total_spent'=>MoneyAmount::fromCents(max(0,
                MoneyAmount::toCents((string) $user->total_spent) - $spentReversedCents))];
        if ($tierReady) $changes['tier_points'] = $tierBalance;
        $user->forceFill($changes)->save();
        $refundChanges = ['points_reversed'=>$reversal, 'points_restored'=>$restored,
            'spent_reversed'=>MoneyAmount::fromCents($spentReversedCents)];
        if ($tierReady) $refundChanges['tier_points_reversed'] = $tierReversal;
        $refund->update($refundChanges);
        MembershipTransaction::create(['user_id'=>$user->id, 'refund_request_id'=>$refund->id,
            'actor_id'=>$actor->id, 'points'=>$restored-$deducted, 'balance_after'=>$balance,
            'description'=>($ticket ? 'Điều chỉnh Stars do hoàn vé #'.$ticket->id
                : 'Điều chỉnh Stars do hoàn bắp nước #'.$refund->food_order_id)
                .($restored ? " · trả lại {$restored} Stars đã đổi" : '')]);
    }

    public function adjust(User $member, int $points, string $reason, User $actor): void
    {
        DB::transaction(function () use ($member, $points, $reason, $actor) {
            $tierReady = $this->tierColumnsReady();
            $user = User::whereKey($member->id)->where('role', 'customer')->lockForUpdate()->firstOrFail();
            $balance = (int) $user->points + $points;
            $tierBalance = $tierReady ? (int) ($user->tier_points ?? $user->points) + $points : $balance;
            if ($points === 0 || $balance < 0 || $balance > 4294967295 || $tierBalance > 4294967295) {
                throw ValidationException::withMessages(['points'=>'Điểm sau điều chỉnh phải từ 0 trở lên và trong giới hạn cho phép.']);
            }
            $changes = ['points'=>$balance, 'membership_level_id'=>$this->levelFor(max(0, $tierBalance))?->id];
            if ($tierReady) $changes['tier_points'] = $tierBalance;
            $user->forceFill($changes)->save();
            MembershipTransaction::create(['user_id'=>$user->id,'actor_id'=>$actor->id,'points'=>$points,'balance_after'=>$balance,'description'=>$reason]);
        });
    }

    private function tierColumnsReady(): bool
    {
        if ($this->tierColumnsReady !== null) return $this->tierColumnsReady;

        $columns = [Schema::hasColumn('users', 'tier_points'),
            Schema::hasColumn('invoices', 'tier_points_earned'),
            Schema::hasColumn('invoices', 'membership_earn_unit'),
            Schema::hasColumn('refund_requests', 'tier_points_reversed')];
        if (count(array_filter($columns)) > 0 && in_array(false, $columns, true)) {
            throw ValidationException::withMessages(['membership' =>
                'Cấu trúc điểm thành viên đang cập nhật dở; cần hoàn tất migration trước khi giao dịch.']);
        }

        return $this->tierColumnsReady = ! in_array(false, $columns, true);
    }
}
