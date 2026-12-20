<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Updater;

/**
 * A complete, ordered migration path from known resource versions to targets.
 *
 * The plan is declarative only. It guarantees that every listed step belongs
 * to a declared resource and that each resource has a gap-free version chain
 * ending at its exact target. It does not execute migrations or claim rollback.
 */
final class MigrationPlan
{
    /** @var array<string, int> */
    private array $sourceVersions;

    /** @var array<string, int> */
    private array $targetVersions;

    /** @var MigrationStep[] */
    private array $steps;

    /**
     * @param array<string, int> $sourceVersions Resource name => current schema version.
     * @param MigrationStep[] $steps Ordered migration steps.
     * @param array<string, int> $targetVersions Resource name => required target schema version.
     */
    public function __construct(array $sourceVersions, array $steps, array $targetVersions)
    {
        if ($sourceVersions === [] || count($sourceVersions) !== count($targetVersions)) {
            throw new UpdaterException('Migration source and target resource sets must match and be non-empty.');
        }

        $sourceKeys = array_keys($sourceVersions);
        $targetKeys = array_keys($targetVersions);
        sort($sourceKeys);
        sort($targetKeys);
        if ($sourceKeys !== $targetKeys) {
            throw new UpdaterException('Migration source and target resource sets must match and be non-empty.');
        }

        if ($steps !== [] && array_keys($steps) !== range(0, count($steps) - 1)) {
            throw new UpdaterException('Migration steps must be provided in a deterministic list.');
        }

        ksort($sourceVersions, SORT_STRING);
        ksort($targetVersions, SORT_STRING);

        foreach ($sourceVersions as $resource => $version) {
            if (
                !is_string($resource)
                || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource) !== 1
                || !is_int($version)
                || $version < 0
                || !is_int($targetVersions[$resource])
                || $targetVersions[$resource] < $version
            ) {
                throw new UpdaterException('Migration plan resource versions are invalid.');
            }
        }

        foreach ($steps as $step) {
            if (!$step instanceof MigrationStep) {
                throw new UpdaterException('Migration plan contains an unsupported step.');
            }
        }

        $current = $sourceVersions;
        $seenIds = [];
        foreach ($steps as $step) {
            $id = $step->id();
            $resource = $step->resource();

            if (isset($seenIds[$id])) {
                throw new UpdaterException('Migration plan contains a duplicate migration identifier.');
            }
            $seenIds[$id] = true;

            if (!array_key_exists($resource, $current)) {
                throw new UpdaterException('Migration step targets an undeclared resource.');
            }
            if ($step->fromVersion() !== $current[$resource]) {
                throw new UpdaterException('Migration plan contains a gap or out-of-order resource version.');
            }
            if ($step->toVersion() > $targetVersions[$resource]) {
                throw new UpdaterException('Migration step exceeds the declared target resource version.');
            }

            $current[$resource] = $step->toVersion();
        }

        if ($current !== $targetVersions) {
            throw new UpdaterException('Migration steps do not reach every declared target resource version.');
        }

        $this->sourceVersions = $sourceVersions;
        $this->targetVersions = $targetVersions;
        $this->steps = array_values($steps);
    }

    /** @return array<string, int> */
    public function sourceVersions(): array
    {
        return $this->sourceVersions;
    }

    /** @return array<string, int> */
    public function targetVersions(): array
    {
        return $this->targetVersions;
    }

    /** @return MigrationStep[] */
    public function steps(): array
    {
        return $this->steps;
    }

    public function totalRequiredFreeBytes(): int
    {
        $total = 0;
        foreach ($this->steps as $step) {
            if ($step->requiredFreeBytes() > PHP_INT_MAX - $total) {
                throw new UpdaterException('Migration plan free-space requirement overflows the platform integer.');
            }
            $total += $step->requiredFreeBytes();
        }

        return $total;
    }
}
