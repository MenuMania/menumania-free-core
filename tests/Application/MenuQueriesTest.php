<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Application;

use MenuMania\FreeCore\Application\MenuNotFoundException;
use MenuMania\FreeCore\Application\MenuQueries;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use PHPUnit\Framework\TestCase;

final class MenuQueriesTest extends TestCase
{
    public function testReturnsActiveCategoriesAndItemsInSortOrderAndKeepsUnavailableItems(): void
    {
        $menu = new Menu(
            'menu-1',
            'Cafe',
            false,
            [
                new Category('category-z', 'menu-1', 'Later', 9),
                new Category('category-a', 'menu-1', 'First', 1),
                new Category('category-hidden', 'menu-1', 'Hidden', 0, false),
            ],
            [
                new MenuItem('item-z', 'category-a', 'Later item', 200, null, true, 8),
                new MenuItem('item-a', 'category-a', 'Unavailable item', 100, 'Note', false, 1, 'media-a'),
                new MenuItem('item-hidden', 'category-a', 'Inactive item', 300, null, true, 0, null, false),
                new MenuItem('item-in-hidden-category', 'category-hidden', 'Hidden category item', 400),
            ]
        );

        $repository = new QueryInMemoryMenuRepository($menu);
        $view = (new MenuQueries($repository))->getMenu('menu-1');

        self::assertSame('menu-1', $view->id());
        self::assertSame('Cafe', $view->title());
        self::assertFalse($view->isActive());
        self::assertSame(['category-a', 'category-z'], array_map(
            static function ($category): string { return $category->id(); },
            $view->categories()
        ));

        $items = $view->categories()[0]->items();
        self::assertSame(['item-a', 'item-z'], array_map(
            static function ($item): string { return $item->id(); },
            $items
        ));
        self::assertFalse($items[0]->isAvailable());
        self::assertSame(100, $items[0]->priceToman());
        self::assertSame('media-a', $items[0]->mediaReference());
        self::assertSame(1, $items[0]->sortOrder());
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

    public function __construct(?Menu $menu)
    {
        $this->menu = $menu;
    }

    public function findById(string $menuId): ?Menu
    {
        return $this->menu !== null && $this->menu->id() === $menuId ? $this->menu : null;
    }

    public function save(Menu $menu): void
    {
        $this->menu = $menu;
    }

    public function delete(string $menuId): void
    {
        if ($this->menu !== null && $this->menu->id() === $menuId) {
            $this->menu = null;
        }
    }
}
