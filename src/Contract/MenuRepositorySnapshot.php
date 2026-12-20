<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use InvalidArgumentException;
use MenuMania\FreeCore\Domain\Menu;

/** A Menu aggregate paired with the persistence revision observed on read. */
final class MenuRepositorySnapshot
{
    private Menu $menu;
    private int $revision;

    public function __construct(Menu $menu, int $revision)
    {
        if ($revision < 1) {
            throw new InvalidArgumentException('A persisted menu revision must be positive.');
        }
        $this->menu = $menu;
        $this->revision = $revision;
    }

    public function menu(): Menu { return $this->menu; }
    public function revision(): int { return $this->revision; }
}
