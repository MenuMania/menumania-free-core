<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Contract;

use MenuMania\\FreeCore\\Domain\\Menu;

/**
 * Persistence boundary for a complete Menu aggregate.
 *
 * Implementations must persist the menu, its categories and its items as one
 * consistent aggregate operation. A failed save must not leave a partially
 * updated aggregate visible to subsequent reads.
 *
 * Tenant scoping and authorization belong to the consuming application's
 * adapter boundary; implementations must enforce the caller's tenant context
 * on every read and write. The Core itself has no tenant or database dependency.
 *
 * This contract intentionally exposes no permanent-delete operation. Domain
 * records are deactivated through immutable state changes and retained.
 */
interface MenuRepository
{
    /** Return the complete aggregate, or null when it does not exist. */
    public function findById(string $menuId): ?Menu;

    /** Atomically create or replace the complete aggregate. */
    public function save(Menu $menu): void;
}
