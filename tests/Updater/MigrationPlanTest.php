<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Updater;

use MenuMania\\FreeCore\\Updater\\MigrationPlan;
use MenuMania\\FreeCore\\Updater\\MigrationStep;
use MenuMania\\FreeCore\\Updater\\UpdaterException;
use PHPUnit\\Framework\\TestCase;

final class MigrationPlanTest extends TestCase
{
    public function testAcceptsCompleteOrderedChainsForIndependentResources(): void
    {
        $plan = new MigrationPlan(
            ['menu' => 1, 'ticket' => 2],
            [
                new MigrationStep('menu-1-2', 'menu', 1, 2, 1024),
                new MigrationStep('ticket-2-3', 'ticket', 2, 3, 2048),
                new MigrationStep('menu-2-4', 'menu', 2, 4, 4096),
            ],
            ['menu' => 4, 'ticket' => 3]
        );

        self::assertSame(['menu' => 1, 'ticket' => 2], $plan->sourceVersions());
        self::assertSame(['menu' => 4, 'ticket' => 3], $plan->targetVersions());
        self::assertCount(3, $plan->steps());
        self::assertSame(7168, $plan->totalRequiredFreeBytes());
    }


    public function testResourceMapKeyOrderDoesNotChangeTheMigrationPlan(): void
    {
        $plan = new MigrationPlan(
            ['ticket' => 1, 'menu' => 1],
            [
                new MigrationStep('menu-1-2', 'menu', 1, 2, 0),
                new MigrationStep('ticket-1-2', 'ticket', 1, 2, 0),
            ],
            ['menu' => 2, 'ticket' => 2]
        );

        self::assertSame(['menu' => 1, 'ticket' => 1], $plan->sourceVersions());
        self::assertSame(['menu' => 2, 'ticket' => 2], $plan->targetVersions());
    }

    public function testRejectsAssociativeStepCollection(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1],
            ['unexpected-key' => new MigrationStep('menu-1-2', 'menu', 1, 2, 0)],
            ['menu' => 2]
        );
    }

    public function testAcceptsResourceWithNoSchemaChange(): void
    {
        $plan = new MigrationPlan(
            ['menu' => 3],
            [],
            ['menu' => 3]
        );

        self::assertSame([], $plan->steps());
        self::assertSame(0, $plan->totalRequiredFreeBytes());
    }

    public function testRejectsMissingResourceSetOrDifferentSourceAndTargetKeys(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(['menu' => 1], [], ['ticket' => 1]);
    }

    public function testRejectsVersionGap(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1],
            [new MigrationStep('menu-2-3', 'menu', 2, 3, 0)],
            ['menu' => 3]
        );
    }

    public function testRejectsIncompletePathToTarget(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1],
            [new MigrationStep('menu-1-2', 'menu', 1, 2, 0)],
            ['menu' => 3]
        );
    }

    public function testRejectsStepForUndeclaredResource(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1],
            [new MigrationStep('ticket-1-2', 'ticket', 1, 2, 0)],
            ['menu' => 1]
        );
    }

    public function testRejectsDuplicateMigrationIdentifiers(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1, 'ticket' => 1],
            [
                new MigrationStep('duplicate', 'menu', 1, 2, 0),
                new MigrationStep('duplicate', 'ticket', 1, 2, 0),
            ],
            ['menu' => 2, 'ticket' => 2]
        );
    }

    public function testRejectsStepBeyondTargetVersion(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationPlan(
            ['menu' => 1],
            [new MigrationStep('menu-1-3', 'menu', 1, 3, 0)],
            ['menu' => 2]
        );
    }

    public function testRejectsInvalidMigrationMetadata(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationStep('../unsafe', 'menu', 1, 2, 0);
    }

    public function testRejectsNegativeFreeSpaceRequirement(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationStep('menu-1-2', 'menu', 1, 2, -1);
    }
}
