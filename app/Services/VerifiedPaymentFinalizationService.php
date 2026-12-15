<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Payments\OnlineCheckoutRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VerifiedPaymentFinalizationService
{
    public function __construct(private readonly OnlineOrderFinalizer $finalizer) {}

    /** Finalize an already verified provider charge, or preserve a refund obligation. */
    public function finalize(int $attemptId): ?Order
    {
        return DB::transaction(function () use ($attemptId): ?Order {
            $attempt = PaymentAttempt::whereKey($attemptId)->lockForUpdate()->firstOrFail();
            if ($attempt->status === 'finalized') {
                return $attempt->order()->firstOrFail();
            }
            if ($attempt->status === 'refund_required') {
                return null;
            }
            if ($attempt->status !== 'verified' || $attempt->provider_transaction_id === null
                || $attempt->currency !== 'VND') {
                throw ValidationException::withMessages(['payment' => 'Giao dịch chưa được cổng thanh toán xác nhận.']);
            }

            $checkout = new OnlineCheckoutRequest(
                (int) $attempt->user_id, (int) $attempt->showtime_id,
                $attempt->seat_codes, $attempt->combo_items, $attempt->promotion_code,
                $attempt->amount_vnd, $attempt->idempotency_key, $attempt->method,
                $attempt->hold_token, $attempt->expires_at->timestamp
            );
            try {
                $order = $this->finalizer->finalize($checkout);
            } catch (ValidationException $exception) {
                $this->requireRefund($attempt, $exception->getMessage());

                return null;
            } catch (ModelNotFoundException) {
                $this->requireRefund($attempt, 'Khách hàng hoặc suất chiếu không còn hợp lệ.');

                return null;
            } catch (QueryException $exception) {
                // A unique active-seat claim means the provider charged after another sale.
                if (! str_contains($exception->getMessage(), 'tickets_active_showtime_seat_unique')
                    && ! str_contains($exception->getMessage(), 'tickets.showtime_id, tickets.seat_id, tickets.active_claim')) {
                    throw $exception;
                }
                $this->requireRefund($attempt, 'Ghế đã được bán trong lúc thanh toán.');

                return null;
            }

            $attempt->update([
                'status' => 'finalized', 'order_id' => $order->id,
                'resolved_at' => now(), 'resolution_reason' => null,
            ]);

            return $order;
        });
    }

    private function requireRefund(PaymentAttempt $attempt, string $reason): void
    {
        $attempt->update([
            'status' => 'refund_required', 'resolved_at' => now(),
            'resolution_reason' => mb_substr($reason, 0, 500),
        ]);
    }
}
