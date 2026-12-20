<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Infrastructure\Filesystem;

use DateTimeImmutable;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Contract\MenuConcurrencyException;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuRepository;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuRepositoryException;
use PHPUnit\Framework\TestCase;

final class FileMenuRepositoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'menumania-core-');
        if ($temporary === false) {
            self::fail('Unable to allocate a temporary test path.');
        }
        unlink($temporary);
        if (!mkdir($temporary, 0700)) {
            self::fail('Unable to create the temporary test directory.');
        }
        $this->directory = $temporary;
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

    public function testRoundTripsCompleteAggregateAndPreservesCollectionOrder(): void
    {
        $first = new Category('category/one', 'menu:one', 'نوشیدنی', 1, false);
        $second = new Category('category-two', 'menu:one', 'غذا', 0, true);
        $tea = new MenuItem('item-one', 'category/one', 'چای', 0, null, false, 4, 'opaque/media/ref', true);
        $food = new MenuItem('item-two', 'category-two', 'غذا', 125000, 'توضیح', true, 0, null, false);
        $menu = new Menu('menu:one', 'کافه نمونه', false, [$first, $second], [$tea, $food]);

        $repository = new FileMenuRepository($this->directory);
        $repository->save($menu, null);

        $loaded = $repository->findById('menu:one');
        self::assertInstanceOf(Menu::class, $loaded);
        self::assertEquals($menu, $loaded);
        self::assertSame(['category/one', 'category-two'], array_map(
            static function (Category $category): string {
                return $category->id();
            },
            $loaded->categories()
        ));
        self::assertSame(['item-one', 'item-two'], array_map(
            static function (MenuItem $item): string {
                return $item->id();
            },
            $loaded->items()
        ));
    }

    public function testMissingMenuReturnsNull(): void
    {
        self::assertNull((new FileMenuRepository($this->directory))->findById('missing'));
    }

    public function testUsesVersionedJsonAndOpaqueHashedFileNames(): void
    {
        $menu = new Menu('../menu/with:unsafe-id', 'Cafe');
        $repository = new FileMenuRepository($this->directory);
        $repository->save($menu, null);

        $dataPath = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $menu->id()) . '.json';
        self::assertFileExists($dataPath);
        self::assertFileExists($this->directory . DIRECTORY_SEPARATOR . hash('sha256', $menu->id()) . '.lock');
        $document = json_decode((string) file_get_contents($dataPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $document['schema_version']);
        self::assertSame(1, $document['revision']);
        self::assertSame($menu->id(), $document['menu']['id']);
        self::assertSame(0600, fileperms($dataPath) & 0777);
    }

    public function testRejectsCorruptJsonWithoutChangingIt(): void
    {
        $path = $this->dataPath('menu-1');
        file_put_contents($path, '{"broken":');
        chmod($path, 0600);

        try {
            (new FileMenuRepository($this->directory))->findById('menu-1');
            self::fail('Corrupt JSON must be rejected.');
        } catch (FileMenuRepositoryException $exception) {
            self::assertSame('The stored menu data is invalid.', $exception->getMessage());
        }

        self::assertSame('{"broken":', file_get_contents($path));
    }

    public function testRejectsUnknownSchemaVersion(): void
    {
        $path = $this->dataPath('menu-1');
        file_put_contents($path, json_encode([
            'schema_version' => 3,
            'menu' => [],
        ], JSON_THROW_ON_ERROR));
        chmod($path, 0600);

        $this->expectException(FileMenuRepositoryException::class);
        (new FileMenuRepository($this->directory))->findById('menu-1');
    }

    public function testRejectsMismatchedStoredIdentifier(): void
    {
        $source = new Menu('source-menu', 'Cafe');
        (new FileMenuRepository($this->directory))->save($source, null);
        copy($this->dataPath('source-menu'), $this->dataPath('different-menu'));

        $this->expectException(FileMenuRepositoryException::class);
        (new FileMenuRepository($this->directory))->findById('different-menu');
    }

    public function testSaveDoesNotOverwriteCorruptExistingData(): void
    {
        $path = $this->dataPath('menu-1');
        file_put_contents($path, 'not-json');
        chmod($path, 0600);
        $before = file_get_contents($path);

        try {
            (new FileMenuRepository($this->directory))->save(new Menu('menu-1', 'Replacement'), null);
            self::fail('Corrupt existing data must not be overwritten.');
        } catch (MenuConcurrencyException $exception) {
            self::assertSame('The menu revision does not match the stored revision.', $exception->getMessage());
        }

        self::assertSame($before, file_get_contents($path));
    }

    public function testEncodingFailureKeepsPreviousCommittedFileIntact(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $original = new Menu('menu-1', 'Original');
        $repository->save($original, null);
        $path = $this->dataPath('menu-1');
        $before = file_get_contents($path);

        try {
            $repository->save(new Menu('menu-1', "\xB1"), $repository->findSnapshotById('menu-1')->revision());
            self::fail('Invalid UTF-8 must fail JSON encoding.');
        } catch (FileMenuRepositoryException $exception) {
            self::assertSame('The menu data could not be encoded.', $exception->getMessage());
        }

        self::assertSame($before, file_get_contents($path));
        self::assertEquals($original, $repository->findById('menu-1'));
    }

    public function testRejectsSymbolicLinkAsStoredData(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'menumania-outside-');
        if ($outside === false) {
            self::fail('Unable to create outside test file.');
        }
        file_put_contents($outside, '{"schema_version":1}');
        $link = $this->dataPath('menu-1');
        if (!symlink($outside, $link)) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileMenuRepositoryException::class);
            (new FileMenuRepository($this->directory))->findById('menu-1');
        } finally {
            unlink($link);
            unlink($outside);
        }
    }


    public function testPerAggregateLockFileSupportsExclusiveLocking(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $repository->save(new Menu('menu-1', 'Cafe'), null);

        $lockPath = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', 'menu-1') . '.lock';
        self::assertSame(0600, fileperms($lockPath) & 0777);

        $first = fopen($lockPath, 'c+b');
        $second = fopen($lockPath, 'c+b');
        self::assertNotFalse($first);
        self::assertNotFalse($second);

        try {
            self::assertTrue(flock($first, LOCK_EX | LOCK_NB));
            self::assertFalse(flock($second, LOCK_EX | LOCK_NB));
            self::assertTrue(flock($first, LOCK_UN));
            self::assertTrue(flock($second, LOCK_EX | LOCK_NB));
        } finally {
            flock($first, LOCK_UN);
            flock($second, LOCK_UN);
            fclose($first);
            fclose($second);
        }
    }

    public function testTwoWritersUsingTheSameRevisionCannotLoseAnUpdate(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $repository->save(new Menu('menu-concurrent', 'Original'), null);

        $firstSnapshot = $repository->findSnapshotById('menu-concurrent');
        $secondSnapshot = $repository->findSnapshotById('menu-concurrent');
        self::assertNotNull($firstSnapshot);
        self::assertNotNull($secondSnapshot);
        self::assertSame(1, $firstSnapshot->revision());
        self::assertSame(1, $secondSnapshot->revision());

        $firstRevision = $repository->save(
            $firstSnapshot->menu()->withTitle('Writer one'),
            $firstSnapshot->revision()
        );
        self::assertSame(2, $firstRevision);

        try {
            $repository->save(
                $secondSnapshot->menu()->withTitle('Writer two'),
                $secondSnapshot->revision()
            );
            self::fail('A stale writer must not overwrite the first writer.');
        } catch (MenuConcurrencyException $exception) {
            self::assertSame('The menu revision does not match the stored revision.', $exception->getMessage());
        }

        $current = $repository->findSnapshotById('menu-concurrent');
        self::assertNotNull($current);
        self::assertSame(2, $current->revision());
        self::assertSame('Writer one', $current->menu()->title());
    }

    public function testCreateOnlySaveCannotReplaceAnExistingMenu(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $repository->save(new Menu('menu-create-only', 'Original'), null);

        $this->expectException(MenuConcurrencyException::class);
        $repository->save(new Menu('menu-create-only', 'Replacement'), null);
    }

    public function testLegacySchemaOneMenuStartsAtRevisionOneAndUpgradesOnWrite(): void
    {
        $menu = new Menu('legacy-menu', 'Legacy');
        $path = $this->dataPath('legacy-menu');
        file_put_contents($path, json_encode([
            'schema_version' => 1,
            'menu' => [
                'id' => $menu->id(),
                'title' => $menu->title(),
                'active' => true,
                'categories' => [],
                'items' => [],
            ],
        ], JSON_THROW_ON_ERROR));
        chmod($path, 0600);

        $repository = new FileMenuRepository($this->directory);
        $snapshot = $repository->findSnapshotById('legacy-menu');
        self::assertNotNull($snapshot);
        self::assertSame(1, $snapshot->revision());

        self::assertSame(2, $repository->save($snapshot->menu()->withTitle('Upgraded'), $snapshot->revision()));
        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $document['schema_version']);
        self::assertSame(2, $document['revision']);
    }

    public function testRejectsMenuFileWithPermissivePermissions(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $repository->save(new Menu('menu-permissions', 'Cafe'), null);
        chmod($this->dataPath('menu-permissions'), 0644);

        $this->expectException(FileMenuRepositoryException::class);
        $repository->findById('menu-permissions');
    }

    public function testRejectsHardLinkedMenuFile(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $repository->save(new Menu('menu-hardlink', 'Cafe'), null);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-menu-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($this->dataPath('menu-hardlink'), $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            $this->expectException(FileMenuRepositoryException::class);
            $repository->findById('menu-hardlink');
        } finally {
            unlink($outside);
        }
    }

    public function testRejectsHardLinkedMenuLockBeforeChangingLinkedFilePermissions(): void
    {
        $repository = new FileMenuRepository($this->directory);
        $menuId = 'menu-lock-hardlink';
        $repository->save(new Menu($menuId, 'Cafe'), null);
        $lockPath = $this->lockPath($menuId);
        chmod($lockPath, 0644);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-menu-lock-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($lockPath, $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            try {
                $repository->findById($menuId);
                self::fail('A hard-linked menu lock must be rejected.');
            } catch (FileMenuRepositoryException $exception) {
                self::assertStringContainsString('lock file is unsafe', $exception->getMessage());
            }
            self::assertSame(0644, fileperms($outside) & 0777);
        } finally {
            unlink($outside);
        }
    }


    public function testSharedMediaIsRetainedUntilTheLastCurrentMenuReferenceIsRemoved(): void
    {
        $clock = new MutableMediaRetentionClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $repository = new FileMenuRepository($this->directory, $clock);
        $repository->save($this->menuWithMedia('menu-a', 'shared-media'), null);
        $repository->save($this->menuWithMedia('menu-b', 'shared-media'), null);

        $first = $repository->findSnapshotById('menu-a');
        self::assertNotNull($first);
        $repository->save(new Menu('menu-a', 'Cafe A'), $first->revision());

        $deleted = [];
        self::assertSame(0, $repository->pruneUnreferencedMedia(
            static function (string $reference) use (&$deleted): void { $deleted[] = $reference; },
            new DateTimeImmutable('2026-01-20T00:00:00+00:00'),
            604800
        ));
        self::assertSame([], $deleted);

        $second = $repository->findSnapshotById('menu-b');
        self::assertNotNull($second);
        $clock->set(new DateTimeImmutable('2026-01-10T00:00:00+00:00'));
        $repository->save(new Menu('menu-b', 'Cafe B'), $second->revision());

        self::assertSame(0, $repository->pruneUnreferencedMedia(
            static function (string $reference) use (&$deleted): void { $deleted[] = $reference; },
            new DateTimeImmutable('2026-01-16T23:59:59+00:00'),
            604800
        ));
        self::assertSame(1, $repository->pruneUnreferencedMedia(
            static function (string $reference) use (&$deleted): void { $deleted[] = $reference; },
            new DateTimeImmutable('2026-01-17T00:00:00+00:00'),
            604800
        ));
        self::assertSame(['shared-media'], $deleted);
    }

    public function testReactivatingMediaResetsItsRetirementClock(): void
    {
        $clock = new MutableMediaRetentionClock(new DateTimeImmutable('2026-02-01T00:00:00+00:00'));
        $repository = new FileMenuRepository($this->directory, $clock);
        $repository->save($this->menuWithMedia('menu-reactivate', 'reused-media'), null);

        $snapshot = $repository->findSnapshotById('menu-reactivate');
        self::assertNotNull($snapshot);
        $repository->save(new Menu('menu-reactivate', 'Cafe'), $snapshot->revision());

        $clock->set(new DateTimeImmutable('2026-02-05T00:00:00+00:00'));
        $snapshot = $repository->findSnapshotById('menu-reactivate');
        self::assertNotNull($snapshot);
        $repository->save($this->menuWithMedia('menu-reactivate', 'reused-media'), $snapshot->revision());

        $clock->set(new DateTimeImmutable('2026-02-06T00:00:00+00:00'));
        $snapshot = $repository->findSnapshotById('menu-reactivate');
        self::assertNotNull($snapshot);
        $repository->save(new Menu('menu-reactivate', 'Cafe'), $snapshot->revision());

        $deleted = [];
        self::assertSame(0, $repository->pruneUnreferencedMedia(
            static function (string $reference) use (&$deleted): void { $deleted[] = $reference; },
            new DateTimeImmutable('2026-02-12T23:59:59+00:00'),
            604800
        ));
        self::assertSame(1, $repository->pruneUnreferencedMedia(
            static function (string $reference) use (&$deleted): void { $deleted[] = $reference; },
            new DateTimeImmutable('2026-02-13T00:00:00+00:00'),
            604800
        ));
        self::assertSame(['reused-media'], $deleted);
    }

    private function menuWithMedia(string $menuId, string $reference): Menu
    {
        $categoryId = 'category-' . $menuId;
        return new Menu(
            $menuId,
            'Cafe',
            false,
            [new Category($categoryId, $menuId, 'Food', 0, false)],
            [new MenuItem('item-' . $menuId, $categoryId, 'Item', 100, null, false, 0, $reference, false)]
        );
    }

    private function lockPath(string $menuId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $menuId) . '.lock';
    }

    private function dataPath(string $menuId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $menuId) . '.json';
    }
}

final class MutableMediaRetentionClock implements Clock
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
