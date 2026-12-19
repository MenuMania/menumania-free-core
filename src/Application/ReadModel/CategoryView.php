<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Application\ReadModel;

/** Immutable merchant-facing category projection, including its active state. */
final class CategoryView
{
    private string $id;
    private string $title;
    private int $sortOrder;
    private bool $active;

    /** @var MenuItemView[] */
    private array $items;

    /**
     * @param MenuItemView[] $items
     */
    public function __construct(string $id, string $title, int $sortOrder, bool $active, array $items)
    {
        $this->id = $id;
        $this->title = $title;
        $this->sortOrder = $sortOrder;
        $this->active = $active;
        $this->items = array_values($items);
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function isActive(): bool { return $this->active; }

    /** @return MenuItemView[] */
    public function items(): array { return $this->items; }
}
