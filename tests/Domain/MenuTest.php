<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use MenuMania\FreeCore\Domain\Money;
use PHPUnit\Framework\TestCase;

final class MenuTest extends TestCase
{
    public function testCreatesRightToLeftMenuByDefault(): void
    {
        $menu = new Menu('menu-1', 'منوی کافه');

        self::assertSame('fa-IR', $menu->locale());
        self::assertSame('rtl', $menu->direction());
        self::assertFalse($menu->isPublished());
        self::assertSame([], $menu->categories());
        self::assertSame([], $menu->items());
    }

    public function testRejectsInvalidDirection(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', 'en', 'sideways');
    }

    public function testAddsCategoryAndItemImmutably(): void
    {
        $menu = new Menu('menu-1', 'Cafe');
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $withCategory = $menu->withCategory($category);
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(12000, 'IRR'));
        $withItem = $withCategory->withItem($item);

        self::assertSame([], $menu->categories());
        self::assertCount(1, $withCategory->categories());
        self::assertCount(1, $withItem->items());
        self::assertSame('item-1', $withItem->items()[0]->id());
    }

    public function testRejectsCategoryFromAnotherMenu(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [
            new Category('category-1', 'other-menu', 'Drinks'),
        ]);
    }

    public function testRejectsItemWithoutCategoryInMenu(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu(
            'menu-1',
            'Cafe',
            'fa-IR',
            'rtl',
            false,
            [],
            [new MenuItem('item-1', 'missing-category', 'Tea', new Money(100, 'IRR'))]
        );
    }

    public function testRejectsDuplicateCategoryIds(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [
            new Category('category-1', 'menu-1', 'Drinks'),
            new Category('category-1', 'menu-1', 'Food'),
        ]);
    }

    public function testRejectsDuplicateItemIds(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category], [
            new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR')),
            new MenuItem('item-1', 'category-1', 'Coffee', new Money(200, 'IRR')),
        ]);
    }

    public function testUpdatesTitleAndPublicationStatusImmutably(): void
    {
        $menu = new Menu('menu-1', 'Cafe');
        $updated = $menu->withTitle('New Cafe')->withPublicationStatus(true);

        self::assertSame('Cafe', $menu->title());
        self::assertFalse($menu->isPublished());
        self::assertSame('New Cafe', $updated->title());
        self::assertTrue($updated->isPublished());
    }

    public function testRemovesItemBeforeRemovingItsCategory(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'));
        $menu = new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category], [$item]);

        $updated = $menu->withoutItem('item-1')->withoutCategory('category-1');

        self::assertCount(1, $menu->items());
        self::assertCount(1, $menu->categories());
        self::assertSame([], $updated->items());
        self::assertSame([], $updated->categories());
    }

    public function testCannotRemoveCategoryThatStillContainsItems(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'));
        $menu = new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category], [$item]);

        $this->expectException(DomainValidationException::class);
        $menu->withoutCategory('category-1');
    }

    public function testRejectsRemovalOfUnknownItem(): void
    {
        $this->expectException(DomainValidationException::class);
        (new Menu('menu-1', 'Cafe'))->withoutItem('missing');
    }
    public function testRejectsDuplicateCategoryWhenAddingToExistingMenu(): void
    {
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory(
            new Category('category-1', 'menu-1', 'Drinks')
        );

        $this->expectException(DomainValidationException::class);
        $menu->withCategory(new Category('category-1', 'menu-1', 'Food'));
    }

    public function testRejectsItemForCategoryOutsideMenuWhenAdding(): void
    {
        $menu = new Menu('menu-1', 'Cafe');

        $this->expectException(DomainValidationException::class);
        $menu->withItem(new MenuItem('item-1', 'other-category', 'Tea', new Money(100, 'IRR')));
    }

    public function testRejectsBlankUpdatedTitle(): void
    {
        $this->expectException(DomainValidationException::class);
        (new Menu('menu-1', 'Cafe'))->withTitle('   ');
    }

    public function testRejectsRemovalOfUnknownCategory(): void
    {
        $this->expectException(DomainValidationException::class);
        (new Menu('menu-1', 'Cafe'))->withoutCategory('missing');
    }

}
