<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Application;

use MenuMania\FreeCore\Application\MenuNotFoundException;
use MenuMania\FreeCore\Application\MenuQueries;
use MenuMania\FreeCore\Contract\MenuConcurrencyException;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Contract\MenuRepositorySnapshot;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use PHPUnit\Framework\TestCase;

final class MenuQueriesTest extends TestCase
{
    public function testReturnsAllCategoriesAndItemsInSortOrderWithTheirStates(): void
    {
        $menu = new Menu(
            'menu-1',
            'Cafe',
            false,
            [
                new Category('category-z', 'menu-1', 'Later', 9),
                new Category('category-a', 'menu-1', 'First', 1),
                new Category('category-hidden', 'menu-1', 'Inactive category', 0, false),
                new Category('category-tie', 'menu-1', 'Tie category', 1),
            ],
            [
                new MenuItem('item-z', 'category-a', 'Later item', 200, null, true, 8),
                new MenuItem('item-a', 'category-a', 'Unavailable item', 100, 'Note', false, 1, 'media-a'),
                new MenuItem('item-hidden', 'category-a', 'Inactive item', 300, null, true, 0, null, false),
                new MenuItem('item-in-hidden-category', 'category-hidden', 'Hidden category item', 400),
                new MenuItem('item-tie-first', 'category-tie', 'Tie first', 500, null, true, 2),
                new MenuItem('item-tie-second', 'category-tie', 'Tie second', 600, null, true, 2),
            ]
        );

        $repository = new QueryInMemoryMenuRepository($menu);
        $view = (new MenuQueries($repository))->getMenu('menu-1');

        self::assertSame('menu-1', $view->id());
        self::assertSame('Cafe', $view->title());
        self::assertFalse($view->isActive());
        self::assertSame(
            ['category-hidden', 'category-a', 'category-tie', 'category-z'],
            array_map(static function ($category): string { return $category->id(); }, $view->categories())
        );
        self::assertFalse($view->categories()[0]->isActive());
        self::assertTrue($view->categories()[1]->isActive());

        $items = $view->categories()[1]->items();
        self::assertSame(
            ['item-hidden', 'item-a', 'item-z'],
            array_map(static function ($item): string { return $item->id(); }, $items)
        );
        self::assertFalse($items[0]->isActive());
        self::assertTrue($items[1]->isActive());
        self::assertFalse($items[1]->isAvailable());
        self::assertSame(100, $items[1]->priceToman());
        self::assertSame('media-a', $items[1]->mediaReference());
        self::assertSame(1, $items[1]->sortOrder());

        self::assertSame(
            ['item-tie-first', 'item-tie-second'],
            array_map(static function ($item): string { return $item->id(); }, $view->categories()[2]->items())
        );
        self::assertCount(1, $view->categories()[0]->items());
    }

    public function testMissingMenuThrowsSpecificException(): void
    {
        $this->expectException(MenuNotFoundException::class);
        (new MenuQueries(new QueryInMemoryMenuRepository(null)))->getMenu('missing');
    }

    public function testQueryDoesNotMutateStoredAggregate(): void
    {
        $menu = new Menu(
            'menu-1',
            'Cafe',
            true,
            [new Category('category-1', 'menu-1', 'Drinks', 5)],
            [new MenuItem('item-1', 'category-1', 'Tea', 100, null, true, 7)]
        );
        $repository = new QueryInMemoryMenuRepository($menu);

        (new MenuQueries($repository))->getMenu('menu-1');

        self::assertSame(5, $repository->findById('menu-1')->categories()[0]->sortOrder());
        self::assertSame(7, $repository->findById('menu-1')->items()[0]->sortOrder());
    }
}

final class QueryInMemoryMenuRepository implements MenuRepository
{
    private ?Menu $menu;
    private int $revision = 1;

    public function __construct(?Menu $menu)
    {
        $this->menu = $menu;
    }

    public function findById(string $menuId): ?Menu
    {
        return $this->menu !== null && $this->menu->id() === $menuId ? $this->menu : null;
    }

    public function findSnapshotById(string $menuId): ?MenuRepositorySnapshot
    {
        $menu = $this->findById($menuId);
        return $menu === null ? null : new MenuRepositorySnapshot($menu, $this->revision);
    }

    public function save(Menu $menu, ?int $expectedRevision): int
    {
        if ($this->menu === null) {
            if ($expectedRevision !== null) {
                throw new MenuConcurrencyException();
            }
            $this->revision = 1;
        } else {
            if ($expectedRevision === null || $expectedRevision !== $this->revision) {
                throw new MenuConcurrencyException();
            }
            $this->revision++;
        }
        $this->menu = $menu;
        return $this->revision;
    }
}
