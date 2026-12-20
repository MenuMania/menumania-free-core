<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater\Infrastructure\Filesystem;

use MenuMania\FreeCore\Updater\Infrastructure\Filesystem\FileUpdaterLock;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class FileUpdaterLockTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-lock-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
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

    public function testAcquiresAndReleasesExclusiveLock(): void
    {
        $lock = new FileUpdaterLock($this->root);
        self::assertFalse($lock->isHeld());
        $lock->acquire();
        self::assertTrue($lock->isHeld());
        $lock->release();
        self::assertFalse($lock->isHeld());
        self::assertSame(0600, fileperms($this->root . '/updater.lock') & 0777);
    }

    public function testRejectsConcurrentLockHolderAndAllowsAcquireAfterRelease(): void
    {
        $first = new FileUpdaterLock($this->root);
        $second = new FileUpdaterLock($this->root);
        $first->acquire();

        try {
            $second->acquire();
            self::fail('A second updater must not acquire an already-held lock.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('Another updater', $exception->getMessage());
        }

        $first->release();
        $second->acquire();
        self::assertTrue($second->isHeld());
        $second->release();
    }

    public function testReleaseWithoutAcquireIsIdempotent(): void
    {
        $lock = new FileUpdaterLock($this->root);
        $lock->release();
        $lock->release();
        self::assertFalse($lock->isHeld());
    }

    public function testRejectsReentrantAcquireOnSameInstance(): void
    {
        $lock = new FileUpdaterLock($this->root);
        $lock->acquire();
        try {
            $this->expectException(UpdaterException::class);
            $lock->acquire();
        } finally {
            $lock->release();
        }
    }


    public function testRefusesToReleaseWhenLockPathWasReplaced(): void
    {
        $lock = new FileUpdaterLock($this->root);
        $lock->acquire();
        rename($this->root . '/updater.lock', $this->root . '/original.lock');
        file_put_contents($this->root . '/updater.lock', '');
        chmod($this->root . '/updater.lock', 0600);

        try {
            $lock->release();
            self::fail('A replaced lock path must not be treated as the held lock inode.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('path changed', $exception->getMessage());
        }

        self::assertTrue($lock->isHeld());
        unset($lock);
    }

    public function testRejectsSymlinkLockFile(): void
    {
        $target = $this->root . '/target';
        file_put_contents($target, '');
        if (!@symlink($target, $this->root . '/updater.lock')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        (new FileUpdaterLock($this->root))->acquire();
    }

    public function testRejectsNonPrivateLockDirectory(): void
    {
        chmod($this->root, 0755);
        $this->expectException(UpdaterException::class);
        new FileUpdaterLock($this->root);
    }

    public function testRejectsInvalidLockFilename(): void
    {
        $this->expectException(UpdaterException::class);
        new FileUpdaterLock($this->root, '../unsafe.lock');
    }
}
