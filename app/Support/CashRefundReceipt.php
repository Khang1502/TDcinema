<?php

namespace App\Support;

use App\Models\RefundRequest;
use Carbon\CarbonInterface;

class CashRefundReceipt
{
    public static function reference(int $refundId, CarbonInterface $settledAt): string
    {
        return 'PC-TD-'.$settledAt->format('Ymd').'-'.str_pad((string) $refundId, 6, '0', STR_PAD_LEFT);
    }

    public static function isIssued(RefundRequest $refund): bool
    {
        return $refund->hasSettlementEvidence()
            && $refund->payment?->method === 'cash'
            && $refund->settlement_reference === self::reference($refund->id, $refund->settled_at);
    }
}
