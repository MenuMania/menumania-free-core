<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Integration;

use DateTimeImmutable;
use MenuMania\FreeCore\Application\MediaRetentionCleanup;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMediaStorage;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuBackupManager;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuRepository;
use PHPUnit\Framework\TestCase;

final class MediaRetentionLifecycleTest extends TestCase
{
    private string $menuDirectory;
    private string $mediaDirectory;
    private string $backupDirectory;

    protected function setUp(): void
    {
        $this->menuDirectory = $this->createPrivateDirectory('menumania-retention-menu-');
        $this->mediaDirectory = $this->createPrivateDirectory('menumania-retention-media-');
        $this->backupDirectory = $this->createPrivateDirectory('menumania-retention-backup-');
    }

    protected function tearDown(): void
    {
        foreach ([$this->menuDirectory, $this->mediaDirectory, $this->backupDirectory] as $directory) {
            $this->removeDirectoryContents($directory);
            rmdir($directory);
        }
    }

    public function testOldBackupDoesNotExtendMediaRetentionAndRestoreCanReferenceMissingMedia(): void
    {
        $clock = new MediaLifecycleTestClock(new DateTimeImmutable('2026-04-01T00:00:00+00:00'));
        $menus = new FileMenuRepository($this->menuDirectory, $clock);
        $media = new FileMediaStorage(
            $this->mediaDirectory,
            new MediaLifecycleTestIdGenerator('media:old-backup'),
            4096,
            ['image/png'],
            $menus,
            $clock
        );
        $reference = $media->store($this->png(), 'image/png');

        $category = new Category('category-1', 'menu-1', 'Food');
        $item = new MenuItem('item-1', 'category-1', 'Dish', 100, null, true, 0, $reference);
        $menus->save(new Menu('menu-1', 'Cafe', true, [$category], [$item]), null);

        $backups = new FileMenuBackupManager(
            $menus,
            new MediaLifecycleTestIdGenerator('backup:old'),
            $this->backupDirectory
        );
        $backupId = $backups->createBackup('menu-1');

        $snapshot = $menus->findSnapshotById('menu-1');
        self::assertNotNull($snapshot);
        $menus->save(
            new Menu('menu-1', 'Cafe', true, [$category], [$item->withMediaReference(null)]),
            $snapshot->revision()
        );

        $clock->set(new DateTimeImmutable('2026-04-08T00:00:00+00:00'));
        $cleanup = new MediaRetentionCleanup($menus, $media, $clock);
        self::assertSame(1, $cleanup->run());
        self::assertNull($media->retrieve($reference));

        $backups->restore($backupId);
        $restored = $menus->findById('menu-1');
        self::assertNotNull($restored);
        self::assertSame($reference, $restored->items()[0]->mediaReference());
        self::assertNull($media->retrieve($reference));
    }

    private function png(): string
    {
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l1sAAAAASUVORK5CYII=',
            true
        );
        if ($bytes === false) {
            self::fail('The PNG test fixture is invalid.');
        }
        return $bytes;
    }

    private function createPrivateDirectory(string $prefix): string
    {
        $temporary = tempnam(sys_get_temp_dir(), $prefix);
        if ($temporary === false) {
            self::fail('Unable to allocate a temporary test path.');
        }
        if (!unlink($temporary) || !mkdir($temporary, 0700)) {
            self::fail('Unable to create a private test directory.');
        }
        return $temporary;
    }

    private function removeDirectoryContents(string $directory): void
    {
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        foreach (glob($directory . DIRECTORY_SEPARATOR . '.*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
    }
}

final class MediaLifecycleTestClock implements Clock
{
    private DateTimeImmutable $current;

    public function __construct(DateTimeImmutable $current)
    {
        $this->current = $current;
    }

    public function set(DateTimeImmutable $current): void
    {
        $this->current = $current;
    }

    public function now(): DateTimeImmutable
    {
        return $this->current;
    }
}

final class MediaLifecycleTestIdGenerator implements IdGenerator
{
    private string $id;

    public function __construct(string $id)
    {
        $this->id = $id;
    }

    public function generate(): string
    {
        return $this->id;
    }
}
