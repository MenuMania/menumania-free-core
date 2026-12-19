<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Application\\ReadModel;

/** Immutable merchant-facing projection of a menu aggregate. */
final class MenuView
{
    private string $id;
    private string $title;
    private bool $active;

    /** @var CategoryView[] */
    private array $categories;

    /**
     * @param CategoryView[] $categories
     */
    public function __construct(string $id, string $title, bool $active, array $categories)
    {
        $this->id = $id;
        $this->title = $title;
        $this->active = $active;
        $this->categories = array_values($categories);
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function isActive(): bool { return $this->active; }

    /** @return CategoryView[] */
    public function categories(): array { return $this->categories; }
}
