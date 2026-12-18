<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

interface IdGenerator
{
    public function generate(): string;
}
