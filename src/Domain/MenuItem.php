<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

final class MenuItem
{
    private string $id;
    private string $categoryId;
    private string $title;
    private ?string $description;
    private int $priceToman;
    private bool $available;
    private bool $active;
    private int $sortOrder;
    private ?string $mediaReference;

    public function __construct(
        string $id,
        string $categoryId,
        string $title,
        int $priceToman,
        ?string $description = null,
        bool $available = true,
        int $sortOrder = 0,
        ?string $mediaReference = null,
        bool $active = true
    ) {
        $id = trim($id);
        $categoryId = trim($categoryId);
        $title = trim($title);
        $description = $description === null ? null : trim($description);
        $mediaReference = $mediaReference === null ? null : trim($mediaReference);

        if ($id === '' || $categoryId === '' || $title === '') {
            throw new DomainValidationException('Menu item id, category id and title are required.');
        }
        if ($priceToman < 0) {
            throw new DomainValidationException('Menu item price in toman cannot be negative.');
        }
        if ($sortOrder < 0) {
            throw new DomainValidationException('Menu item sort order cannot be negative.');
        }

        $this->id = $id;
        $this->categoryId = $categoryId;
        $this->title = $title;
        $this->description = $description === '' ? null : $description;
        $this->priceToman = $priceToman;
        $this->available = $available;
        $this->active = $active;
        $this->sortOrder = $sortOrder;
        $this->mediaReference = $mediaReference === '' ? null : $mediaReference;
    }

    public function id(): string { return $this->id; }
    public function categoryId(): string { return $this->categoryId; }
    public function title(): string { return $this->title; }
    public function description(): ?string { return $this->description; }
    public function priceToman(): int { return $this->priceToman; }
    public function isAvailable(): bool { return $this->available; }
    public function isActive(): bool { return $this->active; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function mediaReference(): ?string { return $this->mediaReference; }

    public function withCategoryId(string $categoryId): self
    {
        $categoryId = trim($categoryId);
        if ($categoryId === '') {
            throw new DomainValidationException('Menu item category id is required.');
        }
        return new self($this->id, $categoryId, $this->title, $this->priceToman, $this->description, $this->available, $this->sortOrder, $this->mediaReference, $this->active);
    }

    public function withTitle(string $title): self
    {
        $title = trim($title);
        if ($title === '') {
            throw new DomainValidationException('Menu item title is required.');
        }
        return new self($this->id, $this->categoryId, $title, $this->priceToman, $this->description, $this->available, $this->sortOrder, $this->mediaReference, $this->active);
    }

    public function withDescription(?string $description): self
    {
        $description = $description === null ? null : trim($description);
        return new self($this->id, $this->categoryId, $this->title, $this->priceToman, $description, $this->available, $this->sortOrder, $this->mediaReference, $this->active);
    }

    public function withPriceToman(int $priceToman): self
    {
        if ($priceToman < 0) {
            throw new DomainValidationException('Menu item price in toman cannot be negative.');
        }
        return new self($this->id, $this->categoryId, $this->title, $priceToman, $this->description, $this->available, $this->sortOrder, $this->mediaReference, $this->active);
    }

    public function withAvailability(bool $available): self
    {
        return new self($this->id, $this->categoryId, $this->title, $this->priceToman, $this->description, $available, $this->sortOrder, $this->mediaReference, $this->active);
    }

    public function withActiveStatus(bool $active): self
    {
        return new self($this->id, $this->categoryId, $this->title, $this->priceToman, $this->description, $this->available, $this->sortOrder, $this->mediaReference, $active);
    }

    public function withSortOrder(int $sortOrder): self
    {
        if ($sortOrder < 0) {
            throw new DomainValidationException('Menu item sort order cannot be negative.');
        }
        return new self($this->id, $this->categoryId, $this->title, $this->priceToman, $this->description, $this->available, $sortOrder, $this->mediaReference, $this->active);
    }

    public function withMediaReference(?string $mediaReference): self
    {
        return new self($this->id, $this->categoryId, $this->title, $this->priceToman, $this->description, $this->available, $this->sortOrder, $mediaReference, $this->active);
    }
}
