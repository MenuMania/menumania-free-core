<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Domain;

use MenuMania\\FreeCore\\Domain\\DomainValidationException;
use MenuMania\\FreeCore\\Domain\\MenuItem;
use PHPUnit\\Framework\\TestCase;

final class MenuItemTest extends TestCase
{
    public function testNormalizesOptionalTextAndPreservesValues(): void
    {
        $item = new MenuItem(' item-1 ', ' category-1 ', ' چای ', 12500, ' توضیحات ', false, 3, ' media-1 ');
        self::assertSame('item-1', $item->id());
        self::assertSame('category-1', $item->categoryId());
        self::assertSame('چای', $item->title());
        self::assertSame('توضیحات', $item->description());
        self::assertSame(12500, $item->priceToman());
        self::assertFalse($item->isAvailable());
        self::assertTrue($item->isActive());
        self::assertSame(3, $item->sortOrder());
        self::assertSame('media-1', $item->mediaReference());
    }

    public function testNormalizesBlankOptionalTextToNull(): void
    {
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100, '   ', true, 0, '  ');
        self::assertNull($item->description());
        self::assertNull($item->mediaReference());
    }

    public function testAcceptsZeroPriceAndRejectsNegativePrice(): void
    {
        self::assertSame(0, (new MenuItem('free', 'category-1', 'Water', 0))->priceToman());
        $this->expectException(DomainValidationException::class);
        new MenuItem('item-1', 'category-1', 'Tea', -1);
    }

    public function testRejectsMissingFieldsAndNegativeSortOrder(): void
    {
        try {
            new MenuItem('item-1', 'category-1', ' ', 100);
            self::fail('Blank title must be rejected.');
        } catch (DomainValidationException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        $this->expectException(DomainValidationException::class);
        new MenuItem('item-1', 'category-1', 'Tea', 100, null, true, -1);
    }

    public function testImmutableUpdatesAndCategoryMove(): void
    {
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100);
        $updated = $item->withTitle('Coffee')->withDescription('Hot')->withPriceToman(250)
            ->withAvailability(false)->withActiveStatus(false)->withSortOrder(4)
            ->withMediaReference('image-2')->withCategoryId('category-2');
        self::assertSame('category-1', $item->categoryId());
        self::assertSame(100, $item->priceToman());
        self::assertSame('category-2', $updated->categoryId());
        self::assertSame('Coffee', $updated->title());
        self::assertSame(250, $updated->priceToman());
        self::assertFalse($updated->isAvailable());
        self::assertFalse($updated->isActive());
        self::assertSame(4, $updated->sortOrder());
        self::assertSame('image-2', $updated->mediaReference());
    }
}
