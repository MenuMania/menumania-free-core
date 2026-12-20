<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Durable maintenance signal for the host application.
 *
 * enter() must block new writes and drain all in-flight writes before it
 * returns. The host request layer must consult isActive() on every write.
 * leave() may resume writes only after the update/recovery is fully verified.
 * The updater lock must be held while entering or leaving the gate.
 */
interface MaintenanceGate
{
    public function enter(string $operationId): void;

    public function leave(string $operationId): void;

    public function isActive(): bool;
}
