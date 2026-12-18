<?php

namespace App\Payments;

final readonly class OnlineCheckoutRequest
{
    /**
     * @param  array<int, string>  $seatCodes
     * @param  array<int|string, array{quantity: int, price: string|float}>  $comboItems
     */
    public function __construct(
        public int $userId,
        public int $showtimeId,
        public array $seatCodes,
        public array $comboItems,
        public ?string $promotionCode,
        public int $amountVnd,
        public string $idempotencyKey,
        public string $method,
        public string $holdToken,
        public int $holdExpiresAt,
        public int $redeemPoints = 0
    ) {}

    public function withAmountVnd(int $amountVnd): self
    {
        return new self($this->userId, $this->showtimeId, $this->seatCodes, $this->comboItems,
            $this->promotionCode, $amountVnd, $this->idempotencyKey, $this->method,
            $this->holdToken, $this->holdExpiresAt, $this->redeemPoints);
    }

    public function withHoldToken(string $holdToken): self
    {
        return new self($this->userId, $this->showtimeId, $this->seatCodes, $this->comboItems,
            $this->promotionCode, $this->amountVnd, $this->idempotencyKey, $this->method,
            $holdToken, $this->holdExpiresAt, $this->redeemPoints);
    }
}
