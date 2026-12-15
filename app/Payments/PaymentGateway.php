<?php

namespace App\Payments;

use DateTimeImmutable;

interface PaymentGateway
{
    public function checkoutUrl(
        string $reference,
        int $amountVnd,
        string $returnUrl,
        string $customerIp,
        string $description,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt
    ): string;

    /** @param array<string, mixed> $payload */
    public function verifyNotification(array $payload): VerifiedGatewayNotification;
}
