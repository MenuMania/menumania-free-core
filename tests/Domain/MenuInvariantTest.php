<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use PHPUnit\Framework\TestCase;

final class MenuInvariantTest extends TestCase
{
    public function testRejectsNonCategoryValuesInCategoryCollection(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', true, ['not-a-category']);
    }

    public function testRejectsNonMenuItemValuesInItemCollection(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', true, [$category], ['not-an-item']);
    }

    public function testRejectsDuplicateItemIdsAndWrongMenuOwnership(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', 100);
        $this->expectException(DomainValidationException::class);
        new Menu('other-menu', 'Other Cafe', true, [$category], [$item]);
    }

    public function testRejectsDuplicateMenuItemIdsInConstructor(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $first = new MenuItem('item-1', 'category-1', 'Tea', 100);
        $second = new MenuItem('item-1', 'category-1', 'Coffee', 200);

        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', true, [$category], [$first, $second]);
    }

    public function testRejectsAddingAnItemWithAnExistingId(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($category)
            ->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100));

        $this->expectException(DomainValidationException::class);
        $menu->withItem(new MenuItem('item-1', 'category-1', 'Coffee', 200));
    }

    public function testAddingItemDoesNotMutateOriginalAggregate(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $menu = (new Menu('menu-1', 'Cafe'))->withCategory($category);
        $updated = $menu->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100));
        self::assertSame([], $menu->items());
        self::assertCount(1, $updated->items());
    }

    public function testZeroPriceIsAcceptedAndNegativePriceRejected(): void
    {
        self::assertSame(0, (new MenuItem('free', 'category-1', 'Water', 0))->priceToman());
        $this->expectException(DomainValidationException::class);
        new MenuItem('item-2', 'category-1', 'Tea', -10);
    }
}
