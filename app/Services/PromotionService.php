<?php

namespace App\Services;

use App\Models\Promotion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PromotionService
{
    public function findAvailable(string $code, bool $lock = false): Promotion
    {
        return $this->findAvailableForUser($code, auth()->user(), $lock);
    }

    public function findAvailableForUser(string $code, ?User $user, bool $lock = false, ?float $total = null, ?int $cinemaId = null, int $memberDiscount = 0): Promotion
    {
        $query = Promotion::available()->eligibleFor($user)->whereRaw('UPPER(code) = ?', [strtoupper(trim($code))]);
        $promotion = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $promotion) {
            throw ValidationException::withMessages(['promo_code' => 'Mã khuyến mãi không tồn tại, đã hết hạn hoặc hết lượt sử dụng.']);
        }
        if (($total !== null && ! $promotion->appliesTo($total, $cinemaId, $memberDiscount))
            || ($cinemaId !== null && $promotion->cinema_id !== null && $promotion->cinema_id !== $cinemaId)) {
            throw ValidationException::withMessages(['promo_code' => 'Mã khuyến mãi không áp dụng cho giá trị đơn hoặc rạp này.']);
        }

        return $promotion;
    }

    /** @return array{member_discount:int,promotion_discount:int,total_discount:int,amount_due:int,ticket_due:float,food_due:float} */
    public function quote(?Promotion $promotion, ?User $user, float $ticketTotal, float $foodTotal, ?int $cinemaId): array
    {
        $gross = max(0, (int) round($ticketTotal + $foodTotal));
        $tierDiscount = $user ? app(MembershipService::class)->discount($user, $gross) : 0;
        $memberDiscount = ! $promotion || $promotion->stack_with_membership ? $tierDiscount : 0;
        $promotionDiscount = $promotion?->discountForOrder($gross, $memberDiscount) ?? 0;
        if ($promotion && ! $promotion->appliesTo($gross, $cinemaId, $memberDiscount)) {
            throw ValidationException::withMessages(['promo_code' => 'Mã khuyến mãi không áp dụng cho giá trị đơn, rạp hoặc ngân sách còn lại.']);
        }

        $amountDue = max(0, $gross - $memberDiscount - $promotionDiscount);
        $ticketBasis = max(0, $ticketTotal);
        $foodBasis = max(0, $foodTotal);
        $ticketDue = min($amountDue, max(0, round($amountDue * $ticketBasis / max(0.01, $ticketBasis + $foodBasis), 2)));

        return ['member_discount' => $memberDiscount, 'promotion_discount' => $promotionDiscount,
            'total_discount' => $memberDiscount + $promotionDiscount, 'amount_due' => $amountDue,
            'ticket_due' => $ticketDue, 'food_due' => round($amountDue - $ticketDue, 2)];
    }

    public function consume(Promotion $promotion, int $discount): void
    {
        if ($discount < 0) throw new \InvalidArgumentException('Discount must not be negative.');
        if ($discount === 0) return;
        $updated = Promotion::whereKey($promotion->id)
            ->where(fn ($query) => $query->whereNull('usage_limit')->orWhere('usage_limit', '>', 0))
            ->where(fn ($query) => $query->whereNull('budget_limit_amount')
                ->orWhereRaw('budget_spent_amount + ? <= budget_limit_amount', [$discount]))
            ->increment('budget_spent_amount', $discount, [
                'usage_limit' => DB::raw('CASE WHEN usage_limit IS NULL THEN NULL ELSE usage_limit - 1 END'),
            ]);
        if (! $updated) {
            throw ValidationException::withMessages(['promo_code' => 'Mã khuyến mãi vừa hết lượt hoặc không đủ ngân sách. Vui lòng chọn mã khác.']);
        }
    }
}
