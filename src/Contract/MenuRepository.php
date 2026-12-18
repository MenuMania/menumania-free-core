<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use MenuMania\FreeCore\Domain\Menu;

interface MenuRepository
{
    public function findById(string $menuId): ?Menu;

    public function save(Menu $menu): void;

    public function delete(string $menuId): void;
}
