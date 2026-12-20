<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use RuntimeException;

/** A stale or conflicting Menu create/update; contains no menu content. */
final class MenuConcurrencyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The menu revision does not match the stored revision.');
    }
}
