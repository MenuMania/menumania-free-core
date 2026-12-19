<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Application;

use RuntimeException;

final class MenuNotFoundException extends RuntimeException
{
    public function __construct(string $menuId)
    {
        parent::__construct('Menu not found: ' . $menuId);
    }
}
