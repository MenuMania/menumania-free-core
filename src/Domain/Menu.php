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

    public function withItem(MenuItem $item): self
    {
        $this->assertCategoryExists($item->categoryId());
        foreach ($this->items as $existing) {
            if ($existing->id() === $item->id()) {
                throw new DomainValidationException('Menu item id already exists in this menu.');
            }
        }
        return new self($this->id, $this->title, $this->active, $this->categories, array_merge($this->items, [$item]));
    }

    public function replaceItem(MenuItem $item): self
    {
        $this->assertCategoryExists($item->categoryId());
        $items = [];
        $found = false;
        foreach ($this->items as $existing) {
            if ($existing->id() === $item->id()) {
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
