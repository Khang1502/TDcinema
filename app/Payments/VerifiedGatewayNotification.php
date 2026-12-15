<?php

namespace App\Payments;

final readonly class VerifiedGatewayNotification
{
    public function __construct(
        public string $reference,
        public ?string $providerTransactionId,
        public int $amountVnd,
        public string $currency,
        public bool $successful,
        public string $responseCode,
        public string $transactionStatus
    ) {
    }
}
