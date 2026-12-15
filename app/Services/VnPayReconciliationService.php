<?php

namespace App\Services;

use App\Models\PaymentAttempt;
use App\Payments\VerifiedGatewayNotification;
use App\Payments\VnPayQueryGateway;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class VnPayReconciliationService
{
    private const MAX_QUERIES = 3;

    public function __construct(
        private readonly PaymentNotificationService $notifications,
        private readonly VerifiedPaymentFinalizationService $finalization
    ) {}

    /** Query a single due attempt once. Provider uncertainty never becomes local payment success. */
    public function reconcile(int $attemptId): string
    {
        $gateway = new VnPayQueryGateway(
            (string) config('payments.vnpay.merchant_code'),
            (string) config('payments.vnpay.hash_secret'),
            (string) config('payments.vnpay.query_url')
        );
        $serverIp = (string) config('payments.vnpay.query_ip');
        if (! filter_var($serverIp, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('VNPay QueryDr server IP is missing or invalid.');
        }

        $claim = DB::transaction(function () use ($attemptId): array {
            $attempt = PaymentAttempt::whereKey($attemptId)->lockForUpdate()->firstOrFail();
            if ($attempt->status === 'verified') {
                return ['verified', $attempt];
            }
            $missingRefundEvidence = $attempt->status === 'refund_required'
                && $attempt->provider_transaction_id === null;
            if (! in_array($attempt->status, ['pending', 'superseded', 'failed'], true)
                && ! $missingRefundEvidence) {
                return ['skipped', $attempt];
            }
            if ($attempt->query_attempts >= self::MAX_QUERIES) {
                return ['manual_review', $attempt];
            }
            $dueAt = $attempt->last_query_at
                ? $attempt->last_query_at->copy()->addMinutes($attempt->query_attempts === 1 ? 5 : 15)
                : $attempt->created_at->copy()->addMinutes(2);
            if ($dueAt->isFuture()) {
                return ['not_due', $attempt];
            }
            $attempt->update([
                'query_attempts' => $attempt->query_attempts + 1,
                'last_query_at' => now(),
            ]);

            return ['query', $attempt];
        });
        [$action, $attempt] = $claim;
        if ($action === 'verified') {
            $this->finalization->finalize($attempt->id);

            return $attempt->fresh()->status;
        }
        if ($action !== 'query') {
            return $action;
        }

        $result = $gateway->query($attempt->reference, $attempt->amount_vnd,
            DateTimeImmutable::createFromInterface($attempt->created_at),
            new DateTimeImmutable('now'), $serverIp);
        PaymentAttempt::whereKey($attempt->id)->update([
            'last_query_response_code' => $result->queryResponseCode,
        ]);
        if ($result->paymentStatus === 'unknown' || $result->paymentStatus === 'pending') {
            return $result->paymentStatus;
        }
        if ($attempt->status === 'refund_required' && $result->paymentStatus === 'failed') {
            return 'refund_required';
        }

        $notification = new VerifiedGatewayNotification(
            $result->reference, $result->providerTransactionId,
            $result->amountVnd, 'VND', $result->paymentStatus === 'success',
            match ($result->paymentStatus) {
                'success' => '00', 'suspected_charge' => '07', default => '02',
            },
            match ($result->paymentStatus) {
                'success' => '00', 'suspected_charge' => '07', default => '02',
            }
        );
        $recorded = $this->notifications->record($notification);
        if ($recorded->status === 'verified') {
            $this->finalization->finalize($recorded->id);
        }

        return $recorded->fresh()->status;
    }
}
