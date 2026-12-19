<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Domain;

use MenuMania\\FreeCore\\Domain\\Category;
use MenuMania\\FreeCore\\Domain\\DomainValidationException;
use MenuMania\\FreeCore\\Domain\\Menu;
use MenuMania\\FreeCore\\Domain\\MenuItem;
use PHPUnit\\Framework\\TestCase;

final class MenuOrderingTest extends TestCase
{
    private function menuWithItems(): Menu
    {
        $menu = (new Menu('menu-1', 'Cafe'))
            ->withCategory(new Category('category-1', 'menu-1', 'Drinks', 8))
            ->withCategory(new Category('category-2', 'menu-1', 'Food', 3));

        return $menu
            ->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100, null, true, 4))
            ->withItem(new MenuItem('item-2', 'category-1', 'Coffee', 200, null, true, 1))
            ->withItem(new MenuItem('item-3', 'category-2', 'Cake', 300, null, true, 9));
    }

    public function testNewItemIsAppendedAfterLastItemInItsCategory(): void
    {
        $menu = $this->menuWithItems();
        $updated = $menu->withItem(new MenuItem('item-4', 'category-1', 'Juice', 150, null, true, 0));

        self::assertSame(2, $updated->items()[3]->sortOrder());
        self::assertSame(4, $menu->items()[0]->sortOrder());
    }

    public function testMovingItemAppendsItToDestinationCategory(): void
    {
        $menu = $this->menuWithItems();
        $moved = $menu->replaceItem($menu->items()[0]->withCategoryId('category-2'));

        $movedItem = null;
        foreach ($moved->items() as $item) {
            if ($item->id() === 'item-1') {
                $movedItem = $item;
            }
        }

        self::assertNotNull($movedItem);
        self::assertSame('category-2', $movedItem->categoryId());
        self::assertSame(1, $movedItem->sortOrder());
        self::assertSame('category-1', $menu->items()[0]->categoryId());
    }

    public function testReordersAllCategoriesAndRenumbersThem(): void
    {
        $menu = $this->menuWithItems();
        $updated = $menu->reorderCategories(['category-2', 'category-1']);

        self::assertSame(['category-2', 'category-1'], array_map(
            static fn (Category $category): string => $category->id(),
            $updated->categories()
        ));
        self::assertSame([0, 1], array_map(
            static fn (Category $category): int => $category->sortOrder(),
            $updated->categories()
        ));
        self::assertSame(8, $menu->categories()[0]->sortOrder());
    }

    public function testReordersItemsOnlyWithinSelectedCategory(): void
    {
        $menu = $this->menuWithItems();
        $updated = $menu->reorderItemsInCategory('category-1', ['item-2', 'item-1']);

        $byId = [];
        foreach ($updated->items() as $item) {
            $byId[$item->id()] = $item;
        }

        self::assertSame(0, $byId['item-2']->sortOrder());
        self::assertSame(1, $byId['item-1']->sortOrder());
        self::assertSame(0, $byId['item-3']->sortOrder());
        self::assertSame(4, $menu->items()[0]->sortOrder());
    }

    public function testRejectsIncompleteCategoryOrder(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->menuWithItems()->reorderCategories(['category-1']);
    }

    public function testRejectsDuplicateItemIdsInOrder(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->menuWithItems()->reorderItemsInCategory('category-1', ['item-1', 'item-1']);
    }

    public function testRejectsUnknownCategoryForItemOrdering(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->menuWithItems()->reorderItemsInCategory('missing', []);
    }

    public function testRejectsForeignOrMissingItemInOrder(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->menuWithItems()->reorderItemsInCategory('category-1', ['item-1', 'item-3']);
    }
}
