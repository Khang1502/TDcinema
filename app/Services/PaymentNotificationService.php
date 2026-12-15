<?php

namespace App\Services;

use App\Models\PaymentAttempt;
use App\Payments\VerifiedGatewayNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentNotificationService
{
    /**
     * Record a provider-verified callback. `verified` means gateway success awaiting
     * a separate order finalizer; this method never issues a ticket or payment row.
     */
    public function record(VerifiedGatewayNotification $notification): PaymentAttempt
    {
        return $this->recordWithOutcome($notification)['attempt'];
    }

    /**
     * The duplicate decision must be read under the same attempt-row lock as the
     * provider status transition. A controller read before this lock can race.
     *
     * @return array{attempt: PaymentAttempt, already_recorded: bool}
     */
    public function recordWithOutcome(VerifiedGatewayNotification $notification): array
    {
        $alreadyRecorded = false;
        try {
            $attempt = DB::transaction(function () use ($notification, &$alreadyRecorded): PaymentAttempt {
                $attempt = PaymentAttempt::where('reference', $notification->reference)
                    ->lockForUpdate()->first();
                if (! $attempt
                    || $attempt->amount_vnd !== $notification->amountVnd
                    || $attempt->currency !== $notification->currency) {
                    throw ValidationException::withMessages(['payment' => 'Giao dịch không khớp yêu cầu thanh toán.']);
                }

                $transactionId = $notification->providerTransactionId;
                $capturedEvidence = $notification->successful
                    || $notification->responseCode === '07'
                    || $notification->transactionStatus === '07';
                $enrichingRefundEvidence = $attempt->status === 'refund_required'
                    && $attempt->provider_transaction_id === null
                    && $transactionId !== null && $capturedEvidence;
                $alreadyRecorded = (in_array($attempt->status,
                    ['verified', 'finalized', 'refund_required'], true)
                    && ! $enrichingRefundEvidence)
                    || ($attempt->status === 'failed' && ! $notification->successful
                        && $notification->responseCode !== '07'
                        && $notification->transactionStatus !== '07');
                if ($attempt->status === 'refund_required'
                    && $attempt->provider_transaction_id === null
                    && $transactionId !== null && $capturedEvidence) {
                    $attempt->update([
                        'provider_transaction_id' => $transactionId,
                        'resolution_reason' => mb_substr(trim((string) $attempt->resolution_reason
                            .' Mã giao dịch cổng được bổ sung sau: '.$transactionId), 0, 500),
                    ]);

                    return $attempt;
                }
                if ($notification->responseCode === '07' || $notification->transactionStatus === '07') {
                    if ($attempt->status === 'refund_required'
                        && $attempt->provider_transaction_id === $transactionId) {
                        return $attempt;
                    }
                    if (! in_array($attempt->status, ['pending', 'superseded', 'failed'], true)) {
                        throw ValidationException::withMessages(['payment' => 'Callback nghi ngờ gian lận mâu thuẫn với trạng thái đã ghi.']);
                    }
                    $previousId = $attempt->provider_transaction_id;
                    $reason = 'Cổng báo đã trừ tiền nhưng giao dịch bị nghi ngờ gian lận; cần đối soát thủ công trước khi hoàn tiền.';
                    if ($previousId !== null && $previousId !== $transactionId) {
                        $reason .= ' Mã callback trước: '.$previousId;
                    }
                    $attempt->update([
                        'status' => 'refund_required',
                        'provider_transaction_id' => $transactionId,
                        'resolution_reason' => mb_substr($reason, 0, 500),
                        'resolved_at' => now(),
                    ]);

                    return $attempt;
                }
                if ($attempt->status === 'failed') {
                    if (! $notification->successful) {
                        if ($attempt->provider_transaction_id !== $transactionId) {
                            throw ValidationException::withMessages(['payment' => 'Callback thanh toán mâu thuẫn với giao dịch thất bại.']);
                        }

                        return $attempt;
                    }
                    if ($transactionId === null || $transactionId === '') {
                        throw ValidationException::withMessages(['payment' => 'Thiếu mã giao dịch cổng thanh toán.']);
                    }
                    $previousId = $attempt->provider_transaction_id;
                    $reason = 'Cổng báo thu tiền sau callback thất bại; cần đối soát và hoàn tiền.';
                    if ($previousId !== null && $previousId !== $transactionId) {
                        $reason .= ' Mã callback thất bại trước: '.$previousId;
                    }
                    $attempt->update([
                        'status' => 'refund_required',
                        'provider_transaction_id' => $transactionId,
                        'resolution_reason' => mb_substr($reason, 0, 500),
                        'resolved_at' => now(),
                    ]);

                    return $attempt;
                }
                if ($attempt->provider_transaction_id !== null
                    && $attempt->provider_transaction_id !== $transactionId) {
                    throw ValidationException::withMessages(['payment' => 'Mã giao dịch cổng thanh toán không khớp.']);
                }

                if (in_array($attempt->status, ['verified', 'finalized', 'refund_required'], true)) {
                    if (! $notification->successful || $transactionId === null
                        || $attempt->provider_transaction_id !== $transactionId) {
                        throw ValidationException::withMessages(['payment' => 'Callback thanh toán mâu thuẫn với giao dịch đã ghi.']);
                    }

                    return $attempt;
                }

                if (! in_array($attempt->status, ['pending', 'superseded'], true)) {
                    throw ValidationException::withMessages(['payment' => 'Trạng thái giao dịch không hợp lệ.']);
                }

                if (! $notification->successful) {
                    // A failed callback for a superseded attempt must not change the current attempt.
                    if ($attempt->status === 'pending') {
                        $attempt->update([
                            'status' => 'failed', 'provider_transaction_id' => $transactionId,
                            'resolved_at' => now(),
                        ]);
                    }

                    return $attempt;
                }

                if ($transactionId === null || $transactionId === '') {
                    throw ValidationException::withMessages(['payment' => 'Thiếu mã giao dịch cổng thanh toán.']);
                }
                $attempt->update([
                    'status' => $attempt->status === 'superseded' || $attempt->expires_at->isPast()
                        ? 'refund_required' : 'verified',
                    'provider_transaction_id' => $transactionId,
                    'resolved_at' => now(),
                ]);

                return $attempt;
            });

            return ['attempt' => $attempt, 'already_recorded' => $alreadyRecorded];
        } catch (UniqueConstraintViolationException $exception) {
            // The unique provider ID is the final defense when two attempts race.
            if ($notification->providerTransactionId !== null
                && PaymentAttempt::where('provider_transaction_id', $notification->providerTransactionId)
                    ->where('reference', '!=', $notification->reference)->exists()) {
                throw ValidationException::withMessages([
                    'payment' => 'Mã giao dịch cổng thanh toán đã thuộc yêu cầu khác.',
                ]);
            }
            throw $exception;
        }
    }
}
