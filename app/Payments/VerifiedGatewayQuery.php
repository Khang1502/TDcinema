<?php

namespace App\Payments;

final readonly class VerifiedGatewayQuery
{
    public function __construct(
        public string $reference,
        public string $queryResponseCode,
        public string $paymentStatus,
        public ?string $providerTransactionId,
        public ?int $amountVnd
    ) {}
}
