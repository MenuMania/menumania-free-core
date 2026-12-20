<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

use MenuMania\FreeCore\Updater\MigrationStep;

/**
 * One host-implemented migration operation.
 *
 * Implementations receive their host-specific persistence adapters through
 * construction. preflight() must not mutate persistent state. apply() must
 * follow the declared step only. verify() must throw unless the target state
 * is fully verified. The updater does not infer success from a void return.
 */
interface Migration
{
    public function step(): MigrationStep;

    /**
     * Validate all preconditions without changing persistent state.
     * The coordinator may call this more than once, including again after
     * maintenance has drained concurrent writes.
     */
    public function preflight(): void;

    /** Apply this migration to its declared resource. */
    public function apply(): void;

    /** Throw unless the resource satisfies the declared target state. */
    public function verify(): void;
}
