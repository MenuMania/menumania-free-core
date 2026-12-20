<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Durable maintenance signal for the host application.
 *
 * The host request layer must consult isActive() and reject guest/merchant
 * writes while maintenance is active. The updater lock must be held while
 * entering or leaving the gate.
 */
interface MaintenanceGate
{
    public function enter(string $operationId): void;

    public function leave(string $operationId): void;

    public function isActive(): bool;
}
