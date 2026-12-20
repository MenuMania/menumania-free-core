<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Integration;

use MenuMania\\FreeCore\\Application\\MenuManagement;
use MenuMania\\FreeCore\\Contract\\IdGenerator;
use MenuMania\\FreeCore\\Domain\\Menu;
use MenuMania\\FreeCore\\Infrastructure\\Filesystem\\FileMenuBackupManager;
use MenuMania\\FreeCore\\Infrastructure\\Filesystem\\FileMenuRepository;
use PHPUnit\\Framework\\TestCase;

final class FileBackedMenuLifecycleTest extends TestCase
{
    private string $menuDirectory;
    private string $backupDirectory;

    protected function setUp(): void
    {
        $this->menuDirectory = $this->createPrivateDirectory('menumania-integration-menu-');
        $this->backupDirectory = $this->createPrivateDirectory('menumania-integration-backup-');
    }

    protected function tearDown(): void
    {
        $this->removeDirectoryContents($this->menuDirectory);
        $this->removeDirectoryContents($this->backupDirectory);
        rmdir($this->menuDirectory);
        rmdir($this->backupDirectory);
    }

    public function testApplicationChangesPersistAndVerifiedBackupRestoresExactAggregate(): void
    {
        $menuId = 'menu:integration';
        $repository = new FileMenuRepository($this->menuDirectory);
        $repository->save(new Menu($menuId, 'کافهٔ آزمایشی'));

        $management = new MenuManagement($repository, new IntegrationSequenceIdGenerator());
        $category = $management->addCategory($menuId, 'نوشیدنی‌ها');
        $item = $management->addMenuItem(
            $menuId,
            $category->id(),
            'چای',
            45000,
            'چای تازه‌دم',
            true,
            'media:opaque-reference'
        );

        $beforeBackup = $repository->findById($menuId);
        self::assertNotNull($beforeBackup);
        self::assertSame($item->id(), $beforeBackup->items()[0]->id());
        self::assertSame('media:opaque-reference', $beforeBackup->items()[0]->mediaReference());

        $backups = new FileMenuBackupManager(
            $repository,
            new IntegrationFixedIdGenerator('backup:integration'),
            $this->backupDirectory
        );
        $backupId = $backups->createBackup($menuId);

        $management->updateMenuItem(
            $menuId,
            $item->id(),
            'چای ویژه',
            62000,
            'توضیح جدید',
            false,
            'media:new-reference'
        );

        $changed = $repository->findById($menuId);
        self::assertNotNull($changed);
        self::assertSame('چای ویژه', $changed->items()[0]->title());
        self::assertSame(62000, $changed->items()[0]->priceToman());

        $backups->restore($backupId);

        self::assertEquals($beforeBackup, $repository->findById($menuId));
    }

    private function createPrivateDirectory(string $prefix): string
    {
        $temporary = tempnam(sys_get_temp_dir(), $prefix);
        if ($temporary === false) {
            self::fail('Unable to allocate an integration test path.');
        }

        if (!unlink($temporary) || !mkdir($temporary, 0700)) {
            self::fail('Unable to create an integration test directory.');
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

final class IntegrationSequenceIdGenerator implements IdGenerator
{
    private int $next = 1;

    public function generate(): string
    {
        return 'integration-id-' . $this->next++;
    }
}

final class IntegrationFixedIdGenerator implements IdGenerator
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
