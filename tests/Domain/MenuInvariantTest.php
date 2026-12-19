<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Domain;

use MenuMania\\FreeCore\\Domain\\Category;
use MenuMania\\FreeCore\\Domain\\DomainValidationException;
use MenuMania\\FreeCore\\Domain\\Menu;
use MenuMania\\FreeCore\\Domain\\MenuItem;
use MenuMania\\FreeCore\\Domain\\Money;
use PHPUnit\\Framework\\TestCase;

final class MenuInvariantTest extends TestCase
{
    public function testRejectsNonCategoryValuesInCategoryCollection(): void
    {
        $this->expectException(DomainValidationException::class);

        new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, ['not-a-category']);
    }

    public function testRejectsNonMenuItemValuesInItemCollection(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');

        $this->expectException(DomainValidationException::class);

        new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category], ['not-an-item']);
    }

    public function testRejectsItemWithCategoryOwnedByAnotherMenu(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'));

        $this->expectException(DomainValidationException::class);

        new Menu('other-menu', 'Other Cafe', 'fa-IR', 'rtl', false, [$category], [$item]);
    }

    public function testRejectsDuplicateItemWhenAddingToExistingMenu(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'));
        $menu = new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category], [$item]);

        $this->expectException(DomainValidationException::class);

        $menu->withItem(new MenuItem('item-1', 'category-1', 'Coffee', new Money(200, 'IRR')));
    }

    public function testAddingAnItemDoesNotMutateTheOriginalAggregate(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks');
        $menu = new Menu('menu-1', 'Cafe', 'fa-IR', 'rtl', false, [$category]);
        $item = new MenuItem('item-1', 'category-1', 'Tea', new Money(100, 'IRR'));

        $updated = $menu->withItem($item);

        self::assertSame([], $menu->items());
        self::assertCount(1, $updated->items());
    }

    public function testZeroMoneyAmountIsAccepted(): void
    {
        $money = new Money(0, ' irr ');

        self::assertSame(0, $money->minorAmount());
        self::assertSame('IRR', $money->currency());
    }

    public function testRejectsCurrencyWithNonAsciiLetters(): void
    {
        $this->expectException(DomainValidationException::class);

        new Money(100, 'IR١');
    }
}
