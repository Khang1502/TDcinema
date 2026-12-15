<?php

namespace App\Services;

use App\Models\PaymentAttempt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentAttemptService
{
    public function __construct(private readonly BookingHoldService $holds) {}

    /**
     * Store a server-verified hold and quote before redirecting to a real gateway.
     * This method does not take payment or issue a ticket.
     *
     * @param  array<string, mixed>  $hold
     * @param  array<int|string, array{quantity: int, price: string}>  $comboItems
     */
    public function open(User $user, array $hold, int $amountVnd, array $comboItems, ?string $promotionCode): PaymentAttempt
    {
        $userId = (int) $user->getKey();
        $showtimeId = (int) ($hold['showtime_id'] ?? 0);
        $holdToken = (string) ($hold['token'] ?? '');
        $expiresAt = (int) ($hold['expires_at'] ?? 0);
        $seats = $hold['seats'] ?? null;
        if ($userId < 1 || (int) ($hold['user_id'] ?? 0) !== $userId
            || $showtimeId < 1 || $holdToken === '' || strlen($holdToken) > 100
            || $expiresAt <= now()->timestamp
            || $expiresAt > now()->addMinutes(BookingHoldService::HOLD_MINUTES)->timestamp
            || ! is_array($seats) || $seats === []
            || count($seats) > (int) config('booking_limits.seats_per_order')
            || count($comboItems) > 100
            || $amountVnd < 1 || $amountVnd > 9999999999) {
            throw ValidationException::withMessages(['payment' => 'Lượt giữ ghế hoặc số tiền không còn hợp lệ.']);
        }
        $seatCodes = array_map(fn ($seat) => strtoupper(trim((string) $seat)), $seats);
        if (count(array_unique($seatCodes)) !== count($seatCodes)
            || collect($seatCodes)->contains(fn ($code) => ! preg_match('/\A[A-Z0-9]{1,8}\z/', $code))) {
            throw ValidationException::withMessages(['seats' => 'Danh sách ghế không hợp lệ.']);
        }
        sort($seatCodes, SORT_STRING);
        ksort($comboItems, SORT_NUMERIC);
        foreach ($comboItems as $id => $item) {
            if (! ctype_digit((string) $id) || (int) $id < 1
                || ! is_array($item)
                || ! isset($item['quantity'], $item['price'])
                || ! is_int($item['quantity']) || $item['quantity'] < 1
                || $item['quantity'] > (int) config('booking_limits.quantity_per_food_item')
                || ! is_string($item['price'])
                || ! preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/', $item['price'])) {
                throw ValidationException::withMessages(['items' => 'Combo không hợp lệ.']);
            }
        }
        $promotionCode = trim((string) $promotionCode);
        if (strlen($promotionCode) > 50) {
            throw ValidationException::withMessages(['promotion' => 'Mã ưu đãi không hợp lệ.']);
        }
        $snapshot = [
            'amount_vnd' => $amountVnd,
            'seat_codes' => $seatCodes,
            'combo_items' => $comboItems,
            'promotion_code' => $promotionCode ?: null,
        ];

        // The IPN finalizer can hold the attempt while waiting for this user's
        // row. Retry the whole checkout transaction after a MySQL deadlock so
        // the charged-attempt check runs again against the committed result.
        return DB::transaction(function () use ($userId, $showtimeId, $holdToken, $expiresAt, $snapshot): PaymentAttempt {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            if ($expiresAt <= now()->timestamp) {
                throw ValidationException::withMessages(['payment' => 'Lượt giữ ghế đã hết hạn.']);
            }
            if (! $this->holds->matchesToken($userId, $showtimeId,
                $snapshot['seat_codes'], $holdToken, $expiresAt)) {
                throw ValidationException::withMessages(['payment' => 'Lượt giữ ghế đã thay đổi. Vui lòng chọn lại ghế.']);
            }
            $charged = PaymentAttempt::where('user_id', $userId)
                ->where('showtime_id', $showtimeId)
                ->where('hold_token', $holdToken)
                ->whereIn('status', ['verified', 'finalized', 'refund_required'])
                ->lockForUpdate()->first();
            if ($charged) {
                throw ValidationException::withMessages([
                    'payment' => 'Lượt thanh toán đã được cổng ghi nhận. Vui lòng kiểm tra trạng thái trước khi thanh toán lại.',
                ]);
            }
            $pending = PaymentAttempt::where('user_id', $userId)
                ->where('showtime_id', $showtimeId)
                ->where('hold_token', $holdToken)
                ->where('status', 'pending')->lockForUpdate()->get();
            foreach ($pending as $attempt) {
                if ($attempt->expires_at->timestamp > now()->timestamp
                    && $attempt->amount_vnd === $snapshot['amount_vnd']
                    && $attempt->seat_codes === $snapshot['seat_codes']
                    && $attempt->combo_items == $snapshot['combo_items']
                    && $attempt->promotion_code === $snapshot['promotion_code']) {
                    return $attempt;
                }
            }
            foreach ($pending as $attempt) {
                $attempt->update(['status' => 'superseded', 'resolved_at' => now()]);
            }

            return PaymentAttempt::create([
                'reference' => 'TD'.strtoupper(bin2hex(random_bytes(12))),
                'idempotency_key' => bin2hex(random_bytes(32)),
                'user_id' => $userId, 'showtime_id' => $showtimeId,
                'method' => 'vnpay', 'hold_token' => $holdToken,
                'seat_codes' => $snapshot['seat_codes'], 'combo_items' => $snapshot['combo_items'],
                'promotion_code' => $snapshot['promotion_code'],
                'amount_vnd' => $snapshot['amount_vnd'], 'currency' => 'VND',
                'status' => 'pending', 'expires_at' => now()->setTimestamp($expiresAt),
            ]);
        }, 3);
    }
}
