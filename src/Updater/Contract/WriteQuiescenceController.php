<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Host request-layer barrier for maintenance quiescence.
 *
 * blockAndDrain() must reject new writes and wait until all in-flight writes
 * have completed. Both methods must be safe to retry for crash recovery.
 */
interface WriteQuiescenceController
{
    public function blockAndDrain(): void;

    public function resume(): void;
}
