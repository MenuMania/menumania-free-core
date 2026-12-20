<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Infrastructure\Filesystem;

use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\MenuConcurrencyException;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Contract\MenuRepositorySnapshot;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuBackupException;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuBackupManager;
use PHPUnit\Framework\TestCase;

final class FileMenuBackupManagerTest extends TestCase
{
    private string $directory;
    private InMemoryBackupMenuRepository $repository;
    private SequenceBackupIdGenerator $ids;
    private FileMenuBackupManager $backups;

    protected function setUp(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'menumania-backup-');
        if ($temporary === false) {
            self::fail('Unable to allocate a temporary test path.');
        }
        unlink($temporary);
        if (!mkdir($temporary, 0700)) {
            self::fail('Unable to create the temporary backup directory.');
        }

        $this->directory = $temporary;
        $this->repository = new InMemoryBackupMenuRepository();
        $this->ids = new SequenceBackupIdGenerator();
        $this->backups = new FileMenuBackupManager($this->repository, $this->ids, $this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '.*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        rmdir($this->directory);
    }

    public function testCreatesVerifiableBackupAndPreservesCompleteAggregate(): void
    {
        $menu = $this->sampleMenu();
        $this->repository->save($menu, null);

        $backupId = $this->backups->createBackup($menu->id());
        $path = $this->backupPath($backupId);
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777);

        $info = $this->backups->inspect($backupId);
        self::assertSame($backupId, $info->backupId());
        self::assertSame($menu->id(), $info->menuId());
        self::assertSame(64, strlen($info->checksum()));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $info->createdAt());

        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $document['format_version']);
        self::assertSame($backupId, $document['backup_id']);
        self::assertSame($menu->id(), $document['menu']['id']);
        self::assertSame($info->checksum(), $document['checksum']);
    }

    public function testRestoreReplacesExistingMenuWithExactBackupAggregate(): void
    {
        $original = $this->sampleMenu();
        $this->repository->save($original, null);
        $backupId = $this->backups->createBackup($original->id());

        $this->repository->save(new Menu('menu/opaque:1', 'Changed'), $this->repository->findSnapshotById('menu/opaque:1')->revision());
        $this->backups->restore($backupId);

        self::assertEquals($original, $this->repository->findById($original->id()));
    }

    public function testRestoreCanRecreateMissingMenu(): void
    {
        $original = $this->sampleMenu();
        $this->repository->save($original, null);
        $backupId = $this->backups->createBackup($original->id());
        $this->repository->remove($original->id());

        $this->backups->restore($backupId);

        self::assertEquals($original, $this->repository->findById($original->id()));
    }

    public function testRejectsBackupForMissingMenu(): void
    {
        $this->expectException(FileMenuBackupException::class);
        $this->backups->createBackup('missing-menu');
    }

    public function testRejectsCorruptJson(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        file_put_contents($this->backupPath($backupId), '{"broken":');

        $this->expectException(FileMenuBackupException::class);
        $this->backups->inspect($backupId);
    }

    public function testRejectsUnknownFormatVersion(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        $document = $this->readDocument($backupId);
        $document['format_version'] = 2;
        file_put_contents($this->backupPath($backupId), json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(FileMenuBackupException::class);
        $this->backups->inspect($backupId);
    }

    public function testRejectsChecksumMismatchAndDoesNotMutateRepository(): void
    {
        $original = $this->sampleMenu();
        $this->repository->save($original, null);
        $backupId = $this->backups->createBackup($original->id());
        $changed = $original->withTitle('Tampered title');
        $document = $this->readDocument($backupId);
        $document['menu']['title'] = $changed->title();
        file_put_contents($this->backupPath($backupId), json_encode($document, JSON_THROW_ON_ERROR));

        $current = new Menu($original->id(), 'Current live menu');
        $this->repository->save($current, $this->repository->findSnapshotById($current->id())->revision());

        try {
            $this->backups->restore($backupId);
            self::fail('A checksum mismatch must prevent restore.');
        } catch (FileMenuBackupException $exception) {
            self::assertSame('The backup checksum does not match.', $exception->getMessage());
        }

        self::assertEquals($current, $this->repository->findById($original->id()));
    }

    public function testRejectsMismatchedBackupIdentifier(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        $document = $this->readDocument($backupId);
        $document['backup_id'] = 'another-id';
        file_put_contents($this->backupPath($backupId), json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(FileMenuBackupException::class);
        $this->backups->inspect($backupId);
    }

    public function testDoesNotOverwriteAnExistingBackupIdentifier(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $firstId = $this->backups->createBackup('menu/opaque:1');
        $before = file_get_contents($this->backupPath($firstId));

        $duplicateManager = new FileMenuBackupManager(
            $this->repository,
            new FixedBackupIdGenerator($firstId),
            $this->directory
        );

        try {
            $duplicateManager->createBackup('menu/opaque:1');
            self::fail('Duplicate backup identifiers must be rejected.');
        } catch (FileMenuBackupException $exception) {
            self::assertSame('A backup with this identifier already exists.', $exception->getMessage());
        }

        self::assertSame($before, file_get_contents($this->backupPath($firstId)));
    }


    public function testEncodingFailureKeepsExistingBackupIntact(): void
    {
        $original = $this->sampleMenu();
        $this->repository->save($original, null);
        $backupId = $this->backups->createBackup($original->id());
        $path = $this->backupPath($backupId);
        $before = file_get_contents($path);

        $this->repository->save(new Menu($original->id(), "\xB1"), $this->repository->findSnapshotById($original->id())->revision());
        $duplicateManager = new FileMenuBackupManager(
            $this->repository,
            new FixedBackupIdGenerator($backupId),
            $this->directory
        );

        try {
            $duplicateManager->createBackup($original->id());
            self::fail('Invalid UTF-8 must fail JSON encoding.');
        } catch (FileMenuBackupException $exception) {
            self::assertSame(
                'The menu backup payload could not be encoded.',
                $exception->getMessage()
            );
        }

        self::assertSame($before, file_get_contents($path));
        self::assertSame($original->id(), $this->backups->inspect($backupId)->menuId());
    }

    public function testUsesHashedOpaqueBackupFileName(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');

        self::assertFileExists($this->directory . DIRECTORY_SEPARATOR . hash('sha256', $backupId) . '.json');
        self::assertFileExists($this->directory . DIRECTORY_SEPARATOR . hash('sha256', $backupId) . '.lock');
    }

    public function testRejectsSymbolicLinkBackupFile(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        $outside = tempnam(sys_get_temp_dir(), 'menumania-backup-outside-');
        if ($outside === false) {
            self::fail('Unable to create outside test file.');
        }
        file_put_contents($outside, '{}');
        $path = $this->backupPath($backupId);
        unlink($path);
        if (!symlink($outside, $path)) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileMenuBackupException::class);
            $this->backups->inspect($backupId);
        } finally {
            unlink($path);
            unlink($outside);
        }
    }

    public function testRejectsBackupWithPermissivePermissions(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        chmod($this->backupPath($backupId), 0644);

        $this->expectException(FileMenuBackupException::class);
        $this->backups->inspect($backupId);
    }

    public function testRejectsHardLinkedBackupFile(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        $outside = tempnam(sys_get_temp_dir(), 'menumania-backup-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($this->backupPath($backupId), $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            $this->expectException(FileMenuBackupException::class);
            $this->backups->inspect($backupId);
        } finally {
            unlink($outside);
        }
    }

    public function testRejectsHardLinkedBackupLockBeforeChangingLinkedFilePermissions(): void
    {
        $this->repository->save($this->sampleMenu(), null);
        $backupId = $this->backups->createBackup('menu/opaque:1');
        $lockPath = $this->lockPath($backupId);
        chmod($lockPath, 0644);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-backup-lock-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($lockPath, $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            try {
                $this->backups->inspect($backupId);
                self::fail('A hard-linked backup lock must be rejected.');
            } catch (FileMenuBackupException $exception) {
                self::assertStringContainsString('lock file is unsafe', $exception->getMessage());
            }
            self::assertSame(0644, fileperms($outside) & 0777);
        } finally {
            unlink($outside);
        }
    }

    private function lockPath(string $backupId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $backupId) . '.lock';
    }

    private function sampleMenu(): Menu
    {
        $categoryOne = new Category('category/one', 'menu/opaque:1', 'نوشیدنی', 2, false);
        $categoryTwo = new Category('category-two', 'menu/opaque:1', 'غذا', 0, true);
        $tea = new MenuItem('item-one', 'category/one', 'چای', 0, null, false, 4, 'opaque/media/ref', true);
        $food = new MenuItem('item-two', 'category-two', 'غذا', 125000, 'توضیح', true, 0, null, false);

        return new Menu('menu/opaque:1', 'کافه نمونه', false, [$categoryOne, $categoryTwo], [$tea, $food]);
    }

    /** @return array<string, mixed> */
    private function readDocument(string $backupId): array
    {
        return json_decode((string) file_get_contents($this->backupPath($backupId)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function backupPath(string $backupId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $backupId) . '.json';
    }
}

final class InMemoryBackupMenuRepository implements MenuRepository
{
    /** @var array<string, Menu> */
    private array $menus = [];

    /** @var array<string, int> */
    private array $revisions = [];

    public function findById(string $menuId): ?Menu
    {
        return $this->menus[$menuId] ?? null;
    }

    public function findSnapshotById(string $menuId): ?MenuRepositorySnapshot
    {
        $menu = $this->findById($menuId);
        return $menu === null ? null : new MenuRepositorySnapshot($menu, $this->revisions[$menuId]);
    }

    public function save(Menu $menu, ?int $expectedRevision): int
    {
        $id = $menu->id();
        $current = $this->revisions[$id] ?? null;
        if ($current === null) {
            if ($expectedRevision !== null) {
                throw new MenuConcurrencyException();
            }
            $next = 1;
        } else {
            if ($expectedRevision === null || $expectedRevision !== $current) {
                throw new MenuConcurrencyException();
            }
            $next = $current + 1;
        }
        $this->menus[$id] = $menu;
        $this->revisions[$id] = $next;
        return $next;
    }

    public function remove(string $menuId): void
    {
        unset($this->menus[$menuId], $this->revisions[$menuId]);
    }
}

final class SequenceBackupIdGenerator implements IdGenerator
{
    private int $next = 1;

    public function generate(): string
    {
        return 'backup/opaque:' . $this->next++;
    }
}


final class FixedBackupIdGenerator implements IdGenerator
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
