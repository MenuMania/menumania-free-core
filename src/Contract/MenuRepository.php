<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use MenuMania\FreeCore\Domain\Menu;

/**
 * Persistence boundary for a complete Menu aggregate.
 *
 * Every mutation must use the revision observed with the aggregate. Implementations
 * compare and replace atomically; null expectedRevision means create-only.
 * Tenant scoping and authorization remain the consuming host's responsibility.
 */
interface MenuRepository
{
    /** Return the complete aggregate, or null when it does not exist. */
    public function findById(string $menuId): ?Menu;

    /** Return the aggregate and the positive persistence revision observed atomically. */
    public function findSnapshotById(string $menuId): ?MenuRepositorySnapshot;

    /**
     * Create only when expectedRevision is null; otherwise replace only when the
     * current revision equals expectedRevision. Return the new positive revision.
     *
     * @throws MenuConcurrencyException when create/update is stale or conflicts.
     */
    public function save(Menu $menu, ?int $expectedRevision): int;
}
