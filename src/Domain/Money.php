<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Domain;

final class Money
{
    private int $minorAmount;
    private string $currency;

    public function __construct(int $minorAmount, string $currency)
    {
        $currency = strtoupper(trim($currency));

        if ($minorAmount < 0) {
            throw new DomainValidationException('Money amount cannot be negative.');
        }

        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new DomainValidationException('Currency must be a three-letter ISO-style code.');
        }

        $this->minorAmount = $minorAmount;
        $this->currency = $currency;
    }

    public function minorAmount(): int
    {
        return $this->minorAmount;
    }

    public function currency(): string
    {
        return $this->currency;
    }
}
