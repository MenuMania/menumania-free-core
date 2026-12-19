<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testNormalizesCurrencyCode(): void
    {
        $money = new Money(1250, 'irr');

        self::assertSame(1250, $money->minorAmount());
        self::assertSame('IRR', $money->currency());
    }

    public function testRejectsNegativeAmount(): void
    {
        $this->expectException(DomainValidationException::class);
        new Money(-1, 'IRR');
    }

    public function testRejectsInvalidCurrencyCode(): void
    {
        $this->expectException(DomainValidationException::class);
        new Money(100, 'IR');
    }
}
