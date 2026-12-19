<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

final class Menu
{
    private string $id;
    private string $title;
    private bool $active;

    /** @var Category[] */
    private array $categories;

    /** @var MenuItem[] */
    private array $items;

    /**
     * @param Category[] $categories
     * @param MenuItem[] $items
     */
    public function __construct(
        string $id,
        string $title,
        bool $active = true,
        array $categories = [],
        array $items = []
    ) {
        $id = trim($id);
        $title = trim($title);
        if ($id === '' || $title === '') {
            throw new DomainValidationException('Menu id and title are required.');
        }

        $categoryIds = [];
        foreach ($categories as $category) {
            if (!$category instanceof Category) {
                throw new DomainValidationException('Menu categories must contain Category instances.');
            }
            if ($category->menuId() !== $id) {
                throw new DomainValidationException('Every category must belong to this menu.');
            }
            if (isset($categoryIds[$category->id()])) {
                throw new DomainValidationException('Category ids must be unique within a menu.');
            }
            $categoryIds[$category->id()] = true;
        }

        $itemIds = [];
        foreach ($items as $item) {
            if (!$item instanceof MenuItem) {
                throw new DomainValidationException('Menu items must contain MenuItem instances.');
            }
            if (!isset($categoryIds[$item->categoryId()])) {
                throw new DomainValidationException('Every menu item must reference a category in this menu.');
            }
            if (isset($itemIds[$item->id()])) {
                throw new DomainValidationException('Menu item ids must be unique within a menu.');
            }
            $itemIds[$item->id()] = true;
        }

        $this->id = $id;
        $this->title = $title;
        $this->active = $active;
        $this->categories = array_values($categories);
        $this->items = array_values($items);
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function isActive(): bool { return $this->active; }
    /** @return Category[] */
    public function categories(): array { return $this->categories; }
    /** @return MenuItem[] */
    public function items(): array { return $this->items; }

    public function withTitle(string $title): self
    {
        $title = trim($title);
        if ($title === '') {
            throw new DomainValidationException('Menu title is required.');
        }
        return new self($this->id, $title, $this->active, $this->categories, $this->items);
    }

    public function withActiveStatus(bool $active): self
    {
        return new self($this->id, $this->title, $active, $this->categories, $this->items);
    }

    public function withCategory(Category $category): self
    {
        if ($category->menuId() !== $this->id) {
            throw new DomainValidationException('Category must belong to this menu.');
        }
        foreach ($this->categories as $existing) {
            if ($existing->id() === $category->id()) {
                throw new DomainValidationException('Category id already exists in this menu.');
            }
        }
        return new self($this->id, $this->title, $this->active, array_merge($this->categories, [$category]), $this->items);
    }

    public function replaceCategory(Category $category): self
    {
        if ($category->menuId() !== $this->id) {
            throw new DomainValidationException('Category must belong to this menu.');
        }
        $categories = [];
        $found = false;
        foreach ($this->categories as $existing) {
            if ($existing->id() === $category->id()) {
                $categories[] = $category;
                $found = true;
            } else {
                $categories[] = $existing;
            }
        }
        if (!$found) {
            throw new DomainValidationException('Category does not exist.');
        }
        return new self($this->id, $this->title, $this->active, $categories, $this->items);
    }

    /**
     * Appends a newly-created item after the current last item in its category.
     */
    public function withItem(MenuItem $item): self
    {
        $this->assertCategoryExists($item->categoryId());
        foreach ($this->items as $existing) {
            if ($existing->id() === $item->id()) {
                throw new DomainValidationException('Menu item id already exists in this menu.');
            }
        }

        $item = $item->withSortOrder($this->nextItemSortOrder($item->categoryId()));
        return new self($this->id, $this->title, $this->active, $this->categories, array_merge($this->items, [$item]));
    }

    public function replaceItem(MenuItem $item): self
    {
        $this->assertCategoryExists($item->categoryId());
        $items = [];
        $found = false;
        foreach ($this->items as $existing) {
            if ($existing->id() === $item->id()) {
                if ($existing->categoryId() !== $item->categoryId()) {
                    $item = $item->withSortOrder($this->nextItemSortOrder($item->categoryId()));
                }
                $items[] = $item;
                $found = true;
            } else {
                $items[] = $existing;
            }
        }
        if (!$found) {
            throw new DomainValidationException('Menu item does not exist.');
        }
        return new self($this->id, $this->title, $this->active, $this->categories, $items);
    }

    /**
     * Replaces the complete category order and normalizes sortOrder to 0..n-1.
     *
     * @param string[] $orderedCategoryIds Every category ID exactly once.
     */
    public function reorderCategories(array $orderedCategoryIds): self
    {
        $byId = [];
        foreach ($this->categories as $category) {
            $byId[$category->id()] = $category;
        }
        $this->assertExactOrderSet($orderedCategoryIds, array_keys($byId), 'category');

        $categories = [];
        foreach ($orderedCategoryIds as $index => $categoryId) {
            $categories[] = $byId[$categoryId]->withSortOrder($index);
        }

        return new self($this->id, $this->title, $this->active, $categories, $this->items);
    }

    /**
     * Replaces the complete order of items in one category and normalizes sortOrder.
     *
     * @param string[] $orderedItemIds Every item in the category exactly once.
     */
    public function reorderItemsInCategory(string $categoryId, array $orderedItemIds): self
    {
        $this->assertCategoryExists($categoryId);
        $byId = [];
        $outsideItems = [];
        foreach ($this->items as $item) {
            if ($item->categoryId() === $categoryId) {
                $byId[$item->id()] = $item;
            } else {
                $outsideItems[] = $item;
            }
        }
        $this->assertExactOrderSet($orderedItemIds, array_keys($byId), 'menu item');

        $orderedItems = [];
        foreach ($orderedItemIds as $index => $itemId) {
            $orderedItems[] = $byId[$itemId]->withSortOrder($index);
        }

        return new self(
            $this->id,
            $this->title,
            $this->active,
            $this->categories,
            array_merge($outsideItems, $orderedItems)
        );
    }

    private function nextItemSortOrder(string $categoryId): int
    {
        $max = -1;
        foreach ($this->items as $item) {
            if ($item->categoryId() === $categoryId) {
                $max = max($max, $item->sortOrder());
            }
        }
        return $max + 1;
    }

    /**
     * @param string[] $provided
     * @param string[] $expected
     */
    private function assertExactOrderSet(array $provided, array $expected, string $kind): void
    {
        if (count($provided) !== count(array_unique($provided))) {
            throw new DomainValidationException('The ' . $kind . ' order cannot contain duplicate ids.');
        }
        $providedSet = $provided;
        $expectedSet = $expected;
        sort($providedSet);
        sort($expectedSet);
        if ($providedSet !== $expectedSet) {
            throw new DomainValidationException('The ' . $kind . ' order must contain every existing id exactly once.');
        }
    }

    private function assertCategoryExists(string $categoryId): void
    {
        foreach ($this->categories as $category) {
            if ($category->id() === $categoryId) {
                return;
            }
        }
        throw new DomainValidationException('Menu item category must belong to this menu.');
    }
}
