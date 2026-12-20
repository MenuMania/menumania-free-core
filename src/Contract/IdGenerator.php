<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

interface IdGenerator
{
    /**
     * Generate an opaque identifier that is never reused within the installation.
     * Media references must not be recycled after their bytes have been retired.
     */
    public function generate(): string;
}
