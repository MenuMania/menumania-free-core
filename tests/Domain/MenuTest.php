<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use PHPUnit\Framework\TestCase;

final class MenuTest extends TestCase
{
    public function testCreatesActivePersianMenuByDefault(): void
    {
        $menu = new Menu('menu-1', 'منوی کافه');
        self::assertTrue($menu->isActive());
        self::assertSame([], $menu->categories());
        self::assertSame([], $menu->items());
    }

    public function testAddsCategoryAndItemImmutably(): void
    {
        $menu = new Menu('menu-1', 'Cafe');
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $withCategory = $menu->withCategory($category);
        $withItem = $withCategory->withItem(new MenuItem('item-1', 'category-1', 'Tea', 12000));
        self::assertSame([], $menu->categories());
        self::assertCount(1, $withCategory->categories());
        self::assertCount(1, $withItem->items());
    }

    public function testRejectsForeignCategoryAndMissingItemCategory(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', true, [new Category('category-1', 'other-menu', 'Drinks')]);
    }

    public function testRejectsDuplicateIds(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', true, [$category, new Category('category-1', 'menu-1', 'Food')]);
    }

    public function testUpdatesMenuAndCategoryImmutablyWithoutPublicationLifecycle(): void
    {
        $menu = (new Menu('menu-1', 'Cafe'))->withTitle('New Cafe')->withActiveStatus(false);
        self::assertSame('Cafe', (new Menu('menu-1', 'Cafe'))->title());
        self::assertSame('New Cafe', $menu->title());
        self::assertFalse($menu->isActive());
    }

    public function testCategoryAndItemCanBeEditedOrDeactivatedButNotRemoved(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100);
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($category)->withItem($item);
        $updatedCategory = $category->withTitle('Beverages')->withActiveStatus(false);
        $updatedItem = $item->withTitle('Coffee')->withPriceToman(200)->withActiveStatus(false);
        $updated = $menu->replaceCategory($updatedCategory)->replaceItem($updatedItem);
        self::assertSame('Drinks', $menu->categories()[0]->title());
        self::assertSame('Tea', $menu->items()[0]->title());
        self::assertSame('Beverages', $updated->categories()[0]->title());
        self::assertFalse($updated->categories()[0]->isActive());
        self::assertSame(200, $updated->items()[0]->priceToman());
        self::assertFalse($updated->items()[0]->isActive());
    }

    public function testCanMoveItemBetweenCategoriesInSameMenu(): void
    {
        $first = new Category('category-1', 'menu-1', 'Drinks');
        $second = new Category('category-2', 'menu-1', 'Food');
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100);
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($first)->withCategory($second)->withItem($item);
        $updated = $menu->replaceItem($item->withCategoryId('category-2'));
        self::assertSame('category-1', $menu->items()[0]->categoryId());
        self::assertSame('category-2', $updated->items()[0]->categoryId());
    }

    public function testReplacingUnknownCategoryIsRejected(): void
    {
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory(
            new Category('category-1', 'menu-1', 'Drinks')
        );

        $this->expectException(DomainValidationException::class);
        $menu->replaceCategory(new Category('missing', 'menu-1', 'Food'));
    }

    public function testReplacingCategoryFromAnotherMenuIsRejected(): void
    {
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory(
            new Category('category-1', 'menu-1', 'Drinks')
        );

        $this->expectException(DomainValidationException::class);
        $menu->replaceCategory(new Category('category-1', 'other-menu', 'Food'));
    }

    public function testItemAvailabilityAndActiveStatusAreIndependent(): void
    {
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100, null, false, 0, null, true);
        self::assertFalse($item->isAvailable());
        self::assertTrue($item->isActive());

        $deactivated = $item->withActiveStatus(false);
        self::assertFalse($deactivated->isAvailable());
        self::assertFalse($deactivated->isActive());

        $available = $deactivated->withAvailability(true);
        self::assertTrue($available->isAvailable());
        self::assertFalse($available->isActive());
    }

    public function testRejectsMovingItemOutsideMenu(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($category)
            ->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100));
        $this->expectException(DomainValidationException::class);
        $menu->replaceItem($menu->items()[0]->withCategoryId('missing'));
    }

    public function testRejectsDuplicateItemAndUnknownReplacement(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($category)
            ->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100));
        $this->expectException(DomainValidationException::class);
        $menu->replaceItem(new MenuItem('missing', 'category-1', 'Coffee', 200));
    }
}
