<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Domain;

final class Category
{
    private string $id;
    private string $menuId;
    private string $title;
    private int $sortOrder;
    private bool $visible;

    public function __construct(
        string $id,
        string $menuId,
        string $title,
        int $sortOrder = 0,
        bool $visible = true
    ) {
        $id = trim($id);
        $menuId = trim($menuId);
        $title = trim($title);

        if ($id === '' || $menuId === '' || $title === '') {
            throw new DomainValidationException('Category id, menu id and title are required.');
        }

        if ($sortOrder < 0) {
            throw new DomainValidationException('Category sort order cannot be negative.');
        }

        $this->id = $id;
        $this->menuId = $menuId;
        $this->title = $title;
        $this->sortOrder = $sortOrder;
        $this->visible = $visible;
    }

    public function id(): string { return $this->id; }
    public function menuId(): string { return $this->menuId; }
    public function title(): string { return $this->title; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function isVisible(): bool { return $this->visible; }
}
