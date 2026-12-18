<?php

namespace App\Services;

use App\Models\{Seat, Showtime, TicketPriceRule, User};
use App\Support\MoneyAmount;
use App\Support\VietnamHolidayCalendar;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class TicketPricingService
{
    /**
     * Return a per-seat price in integer cents. The sale layer converts to
     * database decimals only after it has re-quoted inside its transaction.
     */
    public function quote(Showtime $showtime, Seat $seat, ?User $customer = null, ?string $verifiedAudience = null): array
    {
        $showtime->loadMissing(['movie', 'room']);
        $base = MoneyAmount::toCents((string) $showtime->base_price);
        $seatSurcharge = MoneyAmount::toCents((string) $seat->extra_price);
        $adjustment = 0;
        $applied = [];
        $firstApplied = false;

        $rules = TicketPriceRule::query()->where('active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $showtime->start_time))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $showtime->start_time))
            ->orderByDesc('priority')->orderBy('id')->get();

        foreach ($rules as $rule) {
            if (! $this->matches($rule, $showtime, $seat, $customer, $verifiedAudience)) {
                continue;
            }
            // The highest matching rule wins. Lower rules only contribute
            // when explicitly marked stackable, so ties remain deterministic.
            if ($firstApplied && ! $rule->stackable) {
                continue;
            }
            $amount = MoneyAmount::toCents((string) $rule->amount);
            if ($amount < 0) {
                continue;
            }
            if ($rule->effect === 'fixed_price') {
                if ($firstApplied) {
                    continue;
                }
                $base = $amount;
            } elseif ($rule->effect === 'surcharge') {
                $adjustment += $amount;
            } elseif ($rule->effect === 'discount') {
                $adjustment -= $amount;
            } else {
                continue;
            }
            $firstApplied = true;
            $applied[] = $rule->id;
        }

        $finalPrice = max(0, $base + $seatSurcharge + $adjustment);
        if ($finalPrice > 9_999_999_999) {
            throw ValidationException::withMessages([
                'amount' => 'Giá vé sau khi áp dụng bảng giá vượt giới hạn lưu trữ. Hãy điều chỉnh giá hoặc quy tắc giá.',
            ]);
        }

        return [
            'base_price' => $base,
            'seat_surcharge' => $seatSurcharge,
            'rule_adjustment' => $adjustment,
            'final_price' => $finalPrice,
            'rule_ids' => $applied,
        ];
    }

    private function matches(TicketPriceRule $rule, Showtime $showtime, Seat $seat, ?User $customer, ?string $verifiedAudience): bool
    {
        $conditions = $rule->conditions ?? [];
        $start = $showtime->start_time;
        if (! $start instanceof CarbonInterface || ! is_array($conditions)) {
            return false;
        }
        $supported = ['cinema_id', 'room_id', 'format', 'seat_type', 'showtime_id',
            'weekdays', 'weekend', 'vietnam_holiday', 'holiday_dates', 'time_from', 'time_to', 'audience',
            'min_advance_days', 'max_advance_days'];
        if (array_diff(array_keys($conditions), $supported) !== []) {
            return false;
        }
        $equals = [
            'cinema_id' => $showtime->room?->cinema_id,
            'room_id' => $showtime->room_id,
            'format' => $showtime->room?->type,
            'seat_type' => $seat->seat_type,
            'showtime_id' => $showtime->id,
        ];
        foreach ($equals as $key => $actual) {
            if (array_key_exists($key, $conditions) && (string) $conditions[$key] !== (string) $actual) {
                return false;
            }
        }
        if (isset($conditions['weekdays']) && ! in_array($start->dayOfWeekIso, $conditions['weekdays'], false)) {
            return false;
        }
        if (isset($conditions['weekend']) && (bool) $conditions['weekend'] !== $start->isWeekend()) {
            return false;
        }
        if (isset($conditions['vietnam_holiday'])
            && (bool) $conditions['vietnam_holiday'] !== VietnamHolidayCalendar::isHoliday($start)) {
            return false;
        }
        if (isset($conditions['holiday_dates']) && ! in_array($start->toDateString(), $conditions['holiday_dates'], true)) {
            return false;
        }
        if (isset($conditions['min_advance_days'], $conditions['max_advance_days'])
            && (int) $conditions['max_advance_days'] < (int) $conditions['min_advance_days']) {
            return false;
        }
        $advanceDays = (int) now()->startOfDay()->diffInDays($start->copy()->startOfDay(), false);
        if (isset($conditions['min_advance_days']) && $advanceDays < (int) $conditions['min_advance_days']) {
            return false;
        }
        if (isset($conditions['max_advance_days']) && $advanceDays > (int) $conditions['max_advance_days']) {
            return false;
        }
        $time = $start->format('H:i');
        if (isset($conditions['time_from']) && $time < $conditions['time_from']) {
            return false;
        }
        if (isset($conditions['time_to']) && $time >= $conditions['time_to']) {
            return false;
        }
        if (isset($conditions['audience'])) {
            if ($conditions['audience'] === 'member') {
                return $customer?->role === 'customer';
            }
            return $customer?->role === 'customer' && $verifiedAudience === $conditions['audience'];
        }

        return true;
    }
}
