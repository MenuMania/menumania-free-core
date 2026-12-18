<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\MenuItem;
use MenuMania\FreeCore\Domain\Money;
use PHPUnit\Framework\TestCase;

final class MenuItemTest extends TestCase
{
    public function testNormalizesOptionalTextAndPreservesValues(): void
    {
        $price = new Money(12500, 'IRR');
        $item = new MenuItem(
            ' item-1 ',
            ' category-1 ',
            ' چای ',
            $price,
            ' توضیحات ',
            false,
            3,
            ' media-1 '
        );

        self::assertSame('item-1', $item->id());
        self::assertSame('category-1', $item->categoryId());
        self::assertSame('چای', $item->title());
        self::assertSame('توضیحات', $item->description());
        self::assertSame($price, $item->price());
        self::assertFalse($item->isAvailable());
        self::assertSame(3, $item->sortOrder());
        self::assertSame('media-1', $item->mediaReference());
    }

    public function testNormalizesBlankOptionalTextToNull(): void
    {
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'), '   ', true, 0, '  ');

        self::assertNull($item->description());
        self::assertNull($item->mediaReference());
    }

    public function testRejectsMissingRequiredFields(): void
    {
        $this->expectException(DomainValidationException::class);
        new MenuItem('item-1', 'category-1', ' ', new Money(100, 'IRR'));
    }

    public function testRejectsNegativeSortOrder(): void
    {
        $this->expectException(DomainValidationException::class);
        new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'), null, true, -1);
    }
}
