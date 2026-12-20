<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Application;

use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Contract\MenuRepositorySnapshot;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;

/**
 * Framework-independent application workflows for merchant menu management.
 *
 * Authentication, authorization, tenant scoping and transport are deliberately
 * enforced by the host application before these workflows are invoked.
 */
final class MenuManagement
{
    private MenuRepository $menus;
    private IdGenerator $ids;

    public function __construct(MenuRepository $menus, IdGenerator $ids)
    {
        $this->menus = $menus;
        $this->ids = $ids;
    }

    public function addCategory(string $menuId, string $title): Category
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $category = new Category(
            $this->ids->generate(),
            $menuId,
            $title,
            $this->nextCategorySortOrder($menu)
        );

        $this->menus->save($menu->withCategory($category), $snapshot->revision());

        return $category;
    }

    public function renameCategory(string $menuId, string $categoryId, string $title): Category
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $category = $this->findCategory($menu, $categoryId)->withTitle($title);
        $this->menus->save($menu->replaceCategory($category), $snapshot->revision());

        return $category;
    }

    public function deactivateCategory(string $menuId, string $categoryId): Category
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $category = $this->findCategory($menu, $categoryId)->withActiveStatus(false);
        $this->menus->save($menu->replaceCategory($category), $snapshot->revision());

        return $category;
    }

    public function activateCategory(string $menuId, string $categoryId): Category
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $category = $this->findCategoryIncludingInactive($menu, $categoryId)->withActiveStatus(true);
        $this->menus->save($menu->replaceCategory($category), $snapshot->revision());

        return $category;
    }

    /**
     * Persists the cafe's complete category order using the current menu revision.
     *
     * @param string[] $orderedCategoryIds Every category ID exactly once.
     */
    public function reorderCategories(string $menuId, array $orderedCategoryIds): void
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $reordered = $snapshot->menu()->reorderCategories($orderedCategoryIds);
        $this->menus->save($reordered, $snapshot->revision());
    }

    /**
     * Persists the cafe's complete item order within one category.
     *
     * @param string[] $orderedItemIds Every item in the category exactly once.
     */
    public function reorderMenuItemsInCategory(
        string $menuId,
        string $categoryId,
        array $orderedItemIds
    ): void {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $reordered = $snapshot->menu()->reorderItemsInCategory($categoryId, $orderedItemIds);
        $this->menus->save($reordered, $snapshot->revision());
    }

    public function addMenuItem(
        string $menuId,
        string $categoryId,
        string $title,
        int $priceToman,
        ?string $description = null,
        bool $available = true,
        ?string $mediaReference = null
    ): MenuItem {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $this->findCategory($menu, $categoryId);

        $item = new MenuItem(
            $this->ids->generate(),
            $categoryId,
            $title,
            $priceToman,
            $description,
            $available,
            $this->nextItemSortOrder($menu, $categoryId),
            $mediaReference
        );

        $this->menus->save($menu->withItem($item), $snapshot->revision());

        return $item;
    }

    public function updateMenuItem(
        string $menuId,
        string $itemId,
        string $title,
        int $priceToman,
        ?string $description,
        bool $available,
        ?string $mediaReference
    ): MenuItem {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $existing = $this->findMenuItem($menu, $itemId);
        $updated = $existing
            ->withTitle($title)
            ->withPriceToman($priceToman)
            ->withDescription($description)
            ->withAvailability($available)
            ->withMediaReference($mediaReference);

        $this->menus->save($menu->replaceItem($updated), $snapshot->revision());

        return $updated;
    }

    public function moveMenuItem(string $menuId, string $itemId, string $destinationCategoryId): MenuItem
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $this->findCategory($menu, $destinationCategoryId);
        $item = $this->findMenuItem($menu, $itemId);

        if ($item->categoryId() === $destinationCategoryId) {
            return $item;
        }

        $moved = $item
            ->withCategoryId($destinationCategoryId)
            ->withSortOrder($this->nextItemSortOrder($menu, $destinationCategoryId));

        $this->menus->save($menu->replaceItem($moved), $snapshot->revision());

        return $moved;
    }

    public function deactivateMenuItem(string $menuId, string $itemId): MenuItem
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $item = $this->findMenuItem($menu, $itemId)->withActiveStatus(false);
        $this->menus->save($menu->replaceItem($item), $snapshot->revision());

        return $item;
    }

    public function activateMenuItem(string $menuId, string $itemId): MenuItem
    {
        $snapshot = $this->loadMenuSnapshot($menuId);
        $menu = $snapshot->menu();
        $item = $this->findMenuItemIncludingInactive($menu, $itemId);
        $this->findCategory($menu, $item->categoryId());
        $activated = $item->withActiveStatus(true);
        $this->menus->save($menu->replaceItem($activated), $snapshot->revision());

        return $activated;
    }

    private function loadMenuSnapshot(string $menuId): MenuRepositorySnapshot
    {
        $snapshot = $this->menus->findSnapshotById($menuId);
        if ($snapshot === null) {
            throw new MenuNotFoundException($menuId);
        }

        return $snapshot;
    }

    private function findCategory(Menu $menu, string $categoryId): Category
    {
        $category = $this->findCategoryIncludingInactive($menu, $categoryId);
        if (!$category->isActive()) {
            throw new DomainValidationException('Inactive categories are not available in merchant workflows.');
        }

        return $category;
    }

    private function findCategoryIncludingInactive(Menu $menu, string $categoryId): Category
    {
        foreach ($menu->categories() as $category) {
            if ($category->id() === $categoryId) {
                return $category;
            }
        }

        throw new DomainValidationException('Category does not exist in this menu.');
    }

    private function findMenuItem(Menu $menu, string $itemId): MenuItem
    {
        foreach ($menu->items() as $item) {
            if ($item->id() === $itemId) {
                if (!$item->isActive()) {
                    throw new DomainValidationException('Inactive menu items are not available in merchant workflows.');
                }
                $this->findCategory($menu, $item->categoryId());
                return $item;
            }
        }

        throw new DomainValidationException('Menu item does not exist.');
    }

    private function findMenuItemIncludingInactive(Menu $menu, string $itemId): MenuItem
    {
        foreach ($menu->items() as $item) {
            if ($item->id() === $itemId) {
                return $item;
            }
        }

        throw new DomainValidationException('Menu item does not exist.');
    }

    private function nextCategorySortOrder(Menu $menu): int
    {
        $max = -1;
        foreach ($menu->categories() as $category) {
            $max = max($max, $category->sortOrder());
        }

        return $max + 1;
    }

    private function nextItemSortOrder(Menu $menu, string $categoryId): int
    {
        $max = -1;
        foreach ($menu->items() as $item) {
            if ($item->categoryId() === $categoryId) {
                $max = max($max, $item->sortOrder());
            }
        }

        return $max + 1;
    }
}
