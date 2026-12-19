<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Domain;

final class MenuItem
{
    private string $id;
    private string $categoryId;
    private string $title;
    private ?string $description;
    private Money $price;
    private bool $available;
    private int $sortOrder;
    private ?string $mediaReference;

    public function __construct(
        string $id,
        string $categoryId,
        string $title,
        Money $price,
        ?string $description = null,
        bool $available = true,
        int $sortOrder = 0,
        ?string $mediaReference = null
    ) {
        $id = trim($id);
        $categoryId = trim($categoryId);
        $title = trim($title);
        $description = $description === null ? null : trim($description);
        $mediaReference = $mediaReference === null ? null : trim($mediaReference);

        if ($id === '' || $categoryId === '' || $title === '') {
            throw new DomainValidationException('Menu item id, category id and title are required.');
        }

        if ($sortOrder < 0) {
            throw new DomainValidationException('Menu item sort order cannot be negative.');
        }

        $this->id = $id;
        $this->categoryId = $categoryId;
        $this->title = $title;
        $this->description = $description === '' ? null : $description;
        $this->price = $price;
        $this->available = $available;
        $this->sortOrder = $sortOrder;
        $this->mediaReference = $mediaReference === '' ? null : $mediaReference;
    }

    public function id(): string { return $this->id; }
    public function categoryId(): string { return $this->categoryId; }
    public function title(): string { return $this->title; }
    public function description(): ?string { return $this->description; }
    public function price(): Money { return $this->price; }
    public function isAvailable(): bool { return $this->available; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function mediaReference(): ?string { return $this->mediaReference; }
}
