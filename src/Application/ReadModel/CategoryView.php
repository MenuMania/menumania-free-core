<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Application\\ReadModel;

/** Immutable active category and its active items for the merchant panel. */
final class CategoryView
{
    private string $id;
    private string $title;
    private int $sortOrder;

    /** @var MenuItemView[] */
    private array $items;

    /**
     * @param MenuItemView[] $items
     */
    public function __construct(string $id, string $title, int $sortOrder, array $items)
    {
        $this->id = $id;
        $this->title = $title;
        $this->sortOrder = $sortOrder;
        $this->items = array_values($items);
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function sortOrder(): int { return $this->sortOrder; }

    /** @return MenuItemView[] */
    public function items(): array { return $this->items; }
}
