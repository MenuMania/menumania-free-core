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

    public function __construct(
        string $id,
        string $title,
        string $locale = 'fa-IR',
        string $direction = 'rtl',
        bool $published = false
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

        $this->id = $id;
        $this->title = $title;
        $this->locale = $locale;
        $this->direction = $direction;
        $this->published = $published;
    }

    public function id(): string { return $this->id; }
    public function title(): string { return $this->title; }
    public function locale(): string { return $this->locale; }
    public function direction(): string { return $this->direction; }
    public function isPublished(): bool { return $this->published; }
}
