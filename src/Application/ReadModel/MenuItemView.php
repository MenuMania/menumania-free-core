<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Application\ReadModel;

/** Immutable, transport-neutral menu item data for the merchant panel. */
final class MenuItemView
{
    private string $id;
    private string $title;
    private ?string $description;
    private int $priceToman;
    private bool $available;
    private bool $active;
    private int $sortOrder;
    private ?string $mediaReference;

    public function __construct(
        string $id,
        string $title,
        ?string $description,
        int $priceToman,
        bool $available,
        bool $active,
        int $sortOrder,
        ?string $mediaReference
    ) {
        $this->id = $id;
        $this->title = $title;
        $this->description = $description;
        $this->priceToman = $priceToman;
        $this->available = $available;
        $this->active = $active;
        $this->sortOrder = $sortOrder;
        $this->mediaReference = $mediaReference;
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function description(): ?string { return $this->description; }
    public function priceToman(): int { return $this->priceToman; }
    public function isAvailable(): bool { return $this->available; }
    public function isActive(): bool { return $this->active; }
    public function sortOrder(): int { return $this->sortOrder; }
    public function mediaReference(): ?string { return $this->mediaReference; }
}
