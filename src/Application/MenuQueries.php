<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Application;

use MenuMania\\FreeCore\\Application\\ReadModel\\CategoryView;
use MenuMania\\FreeCore\\Application\\ReadModel\\MenuItemView;
use MenuMania\\FreeCore\\Application\\ReadModel\\MenuView;
use MenuMania\\FreeCore\\Contract\\MenuRepository;
use MenuMania\\FreeCore\\Domain\\Category;
use MenuMania\\FreeCore\\Domain\\Menu;
use MenuMania\\FreeCore\\Domain\\MenuItem;

/**
 * Read-only merchant-panel queries.
 *
 * The host remains responsible for authentication, authorization and tenant scoping.
 */
final class MenuQueries
{
    private MenuRepository $menus;

    public function __construct(MenuRepository $menus)
    {
        $this->menus = $menus;
    }

    public function getMenu(string $menuId): MenuView
    {
        $menu = $this->menus->findById($menuId);
        if ($menu === null) {
            throw new MenuNotFoundException($menuId);
        }

        $categories = $menu->categories();
        usort($categories, [$this, 'compareCategories']);

        $categoryViews = [];
        foreach ($categories as $category) {
            if (!$category->isActive()) {
                continue;
            }

            $items = [];
            foreach ($menu->items() as $item) {
                if ($item->categoryId() === $category->id() && $item->isActive()) {
                    $items[] = $item;
                }
            }
            usort($items, [$this, 'compareItems']);

            $itemViews = [];
            foreach ($items as $item) {
                $itemViews[] = new MenuItemView(
                    $item->id(),
                    $item->title(),
                    $item->description(),
                    $item->priceToman(),
                    $item->isAvailable(),
                    $item->sortOrder(),
                    $item->mediaReference()
                );
            }

            $categoryViews[] = new CategoryView(
                $category->id(),
                $category->title(),
                $category->sortOrder(),
                $itemViews
            );
        }

        return new MenuView(
            $menu->id(),
            $menu->title(),
            $menu->isActive(),
            $categoryViews
        );
    }

    private function compareCategories(Category $left, Category $right): int
    {
        $order = $left->sortOrder() <=> $right->sortOrder();
        return $order !== 0 ? $order : strcmp($left->id(), $right->id());
    }

    private function compareItems(MenuItem $left, MenuItem $right): int
    {
        $order = $left->sortOrder() <=> $right->sortOrder();
        return $order !== 0 ? $order : strcmp($left->id(), $right->id());
    }
}
