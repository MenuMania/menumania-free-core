<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater\Infrastructure\Filesystem;

use DateTimeImmutable;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Updater\Infrastructure\Filesystem\FileMaintenanceGate;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class FileMaintenanceGateTest extends TestCase
{
    private string $root;
    private FileMaintenanceGate $gate;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-maintenance-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $clock = new class implements Clock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-20T02:00:00+00:00');
            }
        };
        $this->gate = new FileMaintenanceGate($this->root, $clock);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testEntersAndLeavesMaintenanceForMatchingOperation(): void
    {
        self::assertFalse($this->gate->isActive());
        $this->gate->enter('update-2026-12-20');
        self::assertTrue($this->gate->isActive());
        self::assertSame(0600, fileperms($this->root . '/maintenance.json') & 0777);

        $this->gate->leave('update-2026-12-20');
        self::assertFalse($this->gate->isActive());
    }


    public function testReenteringSameOperationIsIdempotentForCrashRecovery(): void
    {
        $this->gate->enter('same-update');
        $this->gate->enter('same-update');

        self::assertTrue($this->gate->isActive());
        $this->gate->leave('same-update');
        self::assertFalse($this->gate->isActive());
    }

    public function testRefusesSecondEntryAndDoesNotReplaceCurrentOperation(): void
    {
        $this->gate->enter('first-update');
        $this->expectException(UpdaterException::class);
        $this->gate->enter('second-update');
    }

    public function testLeaveRequiresMatchingOperationId(): void
    {
        $this->gate->enter('first-update');
        try {
            $this->gate->leave('different-update');
            self::fail('A different operation must not clear maintenance.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('does not belong', $exception->getMessage());
        }
        self::assertTrue($this->gate->isActive());
    }

    public function testCorruptMarkerFailsClosed(): void
    {
        file_put_contents($this->root . '/maintenance.json', '{broken');
        chmod($this->root . '/maintenance.json', 0600);

        $this->expectException(UpdaterException::class);
        $this->gate->isActive();
    }

    public function testRejectsSymlinkMarker(): void
    {
        $target = $this->root . '/target';
        file_put_contents($target, '{}');
        if (!@symlink($target, $this->root . '/maintenance.json')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        $this->gate->isActive();
    }

    public function testRejectsNonPrivateControlDirectory(): void
    {
        chmod($this->root, 0755);
        $this->expectException(UpdaterException::class);
        $this->gate->isActive();
    }

    public function testRejectsInvalidOperationId(): void
    {
        $this->expectException(UpdaterException::class);
        $this->gate->enter('../unsafe');
    }
}
