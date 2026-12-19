<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

final class Category
{
    private string $id;
    private string $menuId;
    private string $title;
    private int $sortOrder;
    private bool $active;

    public function __construct(
        string $id,
        string $menuId,
        string $title,
        int $sortOrder = 0,
        bool $active = true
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
        $this->active = $active;
    }

    public function id(): string { return $this->id; }
    public function menuId(): string { return $this->menuId; }
    public function title(): string { return $this->title; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function isActive(): bool { return $this->active; }

    public function withTitle(string $title): self
    {
        $title = trim($title);
        if ($title === '') {
            throw new DomainValidationException('Category title is required.');
        }
        return new self($this->id, $this->menuId, $title, $this->sortOrder, $this->active);
    }

    public function withSortOrder(int $sortOrder): self
    {
        if ($sortOrder < 0) {
            throw new DomainValidationException('Category sort order cannot be negative.');
        }
        return new self($this->id, $this->menuId, $this->title, $sortOrder, $this->active);
    }

    public function withActiveStatus(bool $active): self
    {
        return new self($this->id, $this->menuId, $this->title, $this->sortOrder, $active);
    }
}
