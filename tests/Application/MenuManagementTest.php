<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Application;

use MenuMania\FreeCore\Application\MenuManagement;
use MenuMania\FreeCore\Application\MenuNotFoundException;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\MenuConcurrencyException;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Contract\MenuRepositorySnapshot;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use PHPUnit\Framework\TestCase;

final class MenuManagementTest extends TestCase
{
    private function service(?Menu $menu = null): array
    {
        $repository = new InMemoryMenuRepository($menu);
        $ids = new SequenceIdGenerator();
        return [new MenuManagement($repository, $ids), $repository];
    }

    private function baseMenu(): Menu
    {
        $menu = (new Menu('menu-1', 'Cafe'))
            ->withCategory(new Category('category-1', 'menu-1', 'Drinks', 2))
            ->withCategory(new Category('category-2', 'menu-1', 'Food', 5));

        return $menu
            ->withItem(new MenuItem('item-1', 'category-1', 'Tea', 100, 'Hot', true, 0, 'media-1'))
            ->withItem(new MenuItem('item-2', 'category-2', 'Cake', 200));
    }

    public function testAddCategoryAppendsAfterExistingCategories(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $created = $service->addCategory('menu-1', 'Desserts');

        self::assertSame('generated-1', $created->id());
        self::assertSame(6, $created->sortOrder());
        self::assertSame(3, count($repository->menu()->categories()));
    }

    public function testMissingMenuHasSpecificApplicationException(): void
    {
        [$service] = $this->service();

        $this->expectException(MenuNotFoundException::class);
        $service->addCategory('missing', 'Drinks');
    }

    public function testAddItemAppendsWithinItsCategory(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $created = $service->addMenuItem('menu-1', 'category-1', 'Coffee', 250);

        self::assertSame(1, $created->sortOrder());
        self::assertSame(3, count($repository->menu()->items()));
    }

    public function testUpdateItemPreservesIdentityCategoryAndOrder(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $updated = $service->updateMenuItem(
            'menu-1',
            'item-1',
            'Green tea',
            150,
            'Fresh',
            false,
            'media-2'
        );

        self::assertSame('item-1', $updated->id());
        self::assertSame('category-1', $updated->categoryId());
        self::assertSame(0, $updated->sortOrder());
        self::assertSame('Green tea', $updated->title());
        self::assertSame(150, $updated->priceToman());
        self::assertFalse($updated->isAvailable());
        self::assertSame('media-2', $updated->mediaReference());
        self::assertSame('item-1', $repository->menu()->items()[0]->id());
    }

    public function testReorderCategoriesPersistsTheExactCafeOrder(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $service->reorderCategories('menu-1', ['category-2', 'category-1']);

        $categories = $repository->menu()->categories();
        self::assertSame(['category-2', 'category-1'], array_map(
            static fn (Category $category): string => $category->id(),
            $categories
        ));
        self::assertSame([0, 1], array_map(
            static fn (Category $category): int => $category->sortOrder(),
            $categories
        ));
    }

    public function testReorderCategoriesRejectsIncompleteOrder(): void
    {
        [$service] = $this->service($this->baseMenu());

        $this->expectException(DomainValidationException::class);
        $service->reorderCategories('menu-1', ['category-1']);
    }

    public function testReorderItemsPersistsTheExactOrderWithinOneCategory(): void
    {
        $menu = $this->baseMenu()->withItem(new MenuItem('item-3', 'category-1', 'Coffee', 300));
        [$service, $repository] = $this->service($menu);

        $service->reorderMenuItemsInCategory('menu-1', 'category-1', ['item-3', 'item-1']);

        $items = array_values(array_filter(
            $repository->menu()->items(),
            static fn (MenuItem $item): bool => $item->categoryId() === 'category-1'
        ));
        self::assertSame(['item-3', 'item-1'], array_map(
            static fn (MenuItem $item): string => $item->id(),
            $items
        ));
        self::assertSame([0, 1], array_map(
            static fn (MenuItem $item): int => $item->sortOrder(),
            $items
        ));
    }

    public function testReorderItemsRejectsAnItemFromAnotherCategory(): void
    {
        [$service] = $this->service($this->baseMenu());

        $this->expectException(DomainValidationException::class);
        $service->reorderMenuItemsInCategory('menu-1', 'category-1', ['item-2']);
    }

    public function testMoveItemAppendsToDestinationCategory(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $moved = $service->moveMenuItem('menu-1', 'item-1', 'category-2');

        self::assertSame('category-2', $moved->categoryId());
        self::assertSame(1, $moved->sortOrder());
        self::assertSame('category-2', $repository->menu()->items()[0]->categoryId());
    }

    public function testMoveItemRejectsCategoryOutsideMenu(): void
    {
        [$service] = $this->service($this->baseMenu());

        $this->expectException(DomainValidationException::class);
        $service->moveMenuItem('menu-1', 'item-1', 'foreign-category');
    }

    public function testDeactivationRetainsCategoryAndItemRecords(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $service->deactivateMenuItem('menu-1', 'item-1');
        $service->deactivateCategory('menu-1', 'category-1');

        $saved = $repository->menu();
        self::assertCount(2, $saved->categories());
        self::assertCount(2, $saved->items());
        self::assertFalse($saved->categories()[0]->isActive());
        self::assertFalse($saved->items()[0]->isActive());
    }

    public function testCategoryCanBeReactivated(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());
        $service->deactivateCategory('menu-1', 'category-1');

        $activated = $service->activateCategory('menu-1', 'category-1');

        self::assertTrue($activated->isActive());
        self::assertTrue($repository->menu()->categories()[0]->isActive());
    }

    public function testMenuItemCanBeReactivatedWhenItsCategoryIsActive(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());
        $service->deactivateMenuItem('menu-1', 'item-1');

        $activated = $service->activateMenuItem('menu-1', 'item-1');

        self::assertTrue($activated->isActive());
        self::assertTrue($repository->menu()->items()[0]->isActive());
    }

    public function testMenuItemCannotBeReactivatedUnderInactiveCategory(): void
    {
        [$service] = $this->service($this->baseMenu());
        $service->deactivateMenuItem('menu-1', 'item-1');
        $service->deactivateCategory('menu-1', 'category-1');

        $this->expectException(DomainValidationException::class);
        $service->activateMenuItem('menu-1', 'item-1');
    }

    public function testCategoryDeactivationDoesNotChangeItemStatus(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $service->deactivateCategory('menu-1', 'category-1');

        self::assertFalse($repository->menu()->categories()[0]->isActive());
        self::assertTrue($repository->menu()->items()[0]->isActive());
    }


    public function testCannotAddItemToInactiveCategory(): void
    {
        [$service] = $this->service($this->baseMenu());
        $service->deactivateCategory('menu-1', 'category-1');

        $this->expectException(DomainValidationException::class);
        $service->addMenuItem('menu-1', 'category-1', 'Coffee', 250);
    }

    public function testCannotUpdateItemUnderInactiveCategory(): void
    {
        [$service] = $this->service($this->baseMenu());
        $service->deactivateCategory('menu-1', 'category-1');

        $this->expectException(DomainValidationException::class);
        $service->updateMenuItem('menu-1', 'item-1', 'Tea', 100, null, true, null);
    }

    public function testCannotUpdateAnInactiveItem(): void
    {
        [$service] = $this->service($this->baseMenu());
        $service->deactivateMenuItem('menu-1', 'item-1');

        $this->expectException(DomainValidationException::class);
        $service->updateMenuItem('menu-1', 'item-1', 'Tea', 100, null, true, null);
    }

    public function testAvailabilityAndActiveStatusRemainIndependent(): void
    {
        [$service, $repository] = $this->service($this->baseMenu());

        $service->updateMenuItem('menu-1', 'item-1', 'Tea', 100, 'Hot', false, 'media-1');

        $item = $repository->menu()->items()[0];
        self::assertTrue($item->isActive());
        self::assertFalse($item->isAvailable());
    }
}

/** Minimal test adapter; it stores the complete aggregate in memory. */
final class InMemoryMenuRepository implements MenuRepository
{
    private ?Menu $stored;
    private int $revision = 1;

    public function __construct(?Menu $menu)
    {
        $this->stored = $menu;
    }

    public function findById(string $menuId): ?Menu
    {
        return $this->stored !== null && $this->stored->id() === $menuId
            ? $this->stored
            : null;
    }

    public function findSnapshotById(string $menuId): ?MenuRepositorySnapshot
    {
        $menu = $this->findById($menuId);
        return $menu === null ? null : new MenuRepositorySnapshot($menu, $this->revision);
    }

    public function save(Menu $menu, ?int $expectedRevision): int
    {
        if ($this->stored === null) {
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
        $this->stored = $menu;
        return $this->revision;
    }

    public function menu(): Menu
    {
        if ($this->stored === null) {
            throw new \LogicException('No menu stored.');
        }
        return $this->stored;
    }
}

/** Deterministic ID adapter for application tests. */
final class SequenceIdGenerator implements IdGenerator
{
    private int $next = 1;

    public function generate(): string
    {
        return 'generated-' . $this->next++;
    }
}
