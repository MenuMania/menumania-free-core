<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Domain;

final class Menu
{
    private string $id;
    private string $title;
    private string $locale;
    private string $direction;
    private bool $published;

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
        string $locale = 'fa-IR',
        string $direction = 'rtl',
        bool $published = false,
        array $categories = [],
        array $items = []
    ) {
        $id = trim($id);
        $title = trim($title);
        $locale = trim($locale);
        $direction = strtolower(trim($direction));

        if ($id === '' || $title === '' || $locale === '') {
            throw new DomainValidationException('Menu id, title and locale are required.');
        }

        if (!in_array($direction, ['ltr', 'rtl'], true)) {
            throw new DomainValidationException('Menu direction must be ltr or rtl.');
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
        $this->locale = $locale;
        $this->direction = $direction;
        $this->published = $published;
        $this->categories = array_values($categories);
        $this->items = array_values($items);
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function locale(): string { return $this->locale; }
    public function direction(): string { return $this->direction; }
    public function isPublished(): bool { return $this->published; }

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

        return new self($this->id, $title, $this->locale, $this->direction, $this->published, $this->categories, $this->items);
    }

    public function withPublicationStatus(bool $published): self
    {
        return new self($this->id, $this->title, $this->locale, $this->direction, $published, $this->categories, $this->items);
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

        return new self(
            $this->id,
            $this->title,
            $this->locale,
            $this->direction,
            $this->published,
            array_merge($this->categories, [$category]),
            $this->items
        );
    }

    public function withItem(MenuItem $item): self
    {
        $categoryExists = false;
        foreach ($this->categories as $category) {
            if ($category->id() === $item->categoryId()) {
                $categoryExists = true;
                break;
            }
        }

        if (!$categoryExists) {
            throw new DomainValidationException('Menu item category must belong to this menu.');
        }

        foreach ($this->items as $existing) {
            if ($existing->id() === $item->id()) {
                throw new DomainValidationException('Menu item id already exists in this menu.');
            }
        }

        return new self(
            $this->id,
            $this->title,
            $this->locale,
            $this->direction,
            $this->published,
            $this->categories,
            array_merge($this->items, [$item])
        );
    }

    public function withoutItem(string $itemId): self
    {
        $itemId = trim($itemId);
        if ($itemId === '') {
            throw new DomainValidationException('Menu item id is required.');
        }

        $items = array_values(array_filter(
            $this->items,
            static fn (MenuItem $item): bool => $item->id() !== $itemId
        ));

        if (count($items) === count($this->items)) {
            throw new DomainValidationException('Menu item does not exist.');
        }

        return new self($this->id, $this->title, $this->locale, $this->direction, $this->published, $this->categories, $items);
    }

    public function withoutCategory(string $categoryId): self
    {
        $categoryId = trim($categoryId);
        if ($categoryId === '') {
            throw new DomainValidationException('Category id is required.');
        }

        foreach ($this->items as $item) {
            if ($item->categoryId() === $categoryId) {
                throw new DomainValidationException('Category cannot be removed while it contains menu items.');
            }
        }

        $categories = array_values(array_filter(
            $this->categories,
            static fn (Category $category): bool => $category->id() !== $categoryId
        ));

        if (count($categories) === count($this->categories)) {
            throw new DomainValidationException('Category does not exist.');
        }

        return new self($this->id, $this->title, $this->locale, $this->direction, $this->published, $categories, $this->items);
    }
}
