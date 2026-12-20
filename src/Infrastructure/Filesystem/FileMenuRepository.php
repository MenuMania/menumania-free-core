<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Infrastructure\Filesystem;

use DateTimeImmutable;
use JsonException;
use MenuMania\FreeCore\Contract\MenuConcurrencyException;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Contract\MediaRetentionRepository;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Contract\MenuRepositorySnapshot;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use Throwable;

/**
 * JSON-backed, single-installation persistence for complete Menu aggregates.
 *
 * The configured directory must be private to the application and outside
 * the public web root. The host remains responsible for authorization.
 */
final class FileMenuRepository implements MenuRepository, MediaRetentionRepository
{
    private string $directory;
    private ?Clock $clock;

    public function __construct(string $directory, ?Clock $clock = null)
    {
        if ($directory === '' || is_link($directory)) {
            throw new FileMenuRepositoryException('The menu storage directory is invalid.');
        }

        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new FileMenuRepositoryException('The menu storage directory is unavailable.');
        }

        $this->directory = $resolved === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->clock = $clock;
    }

    public function findById(string $menuId): ?Menu
    {
        $snapshot = $this->findSnapshotById($menuId);
        return $snapshot === null ? null : $snapshot->menu();
    }

    public function findSnapshotById(string $menuId): ?MenuRepositorySnapshot
    {
        $menuId = trim($menuId);
        if ($menuId === '') {
            throw new FileMenuRepositoryException('A menu identifier is required.');
        }

        $lock = $this->openLock($menuId);
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new FileMenuRepositoryException('The menu could not be locked for reading.');
            }

            $path = $this->dataPath($menuId);
            if (@lstat($path) === false) {
                return null;
            }

            return $this->readStoredMenu($path, $menuId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function save(Menu $menu, ?int $expectedRevision): int
    {
        if ($expectedRevision !== null && $expectedRevision < 1) {
            throw new MenuConcurrencyException();
        }

        $menuId = $menu->id();
        // Serialize Menu mutations with media cleanup across the whole repository.
        $coordinationLock = $this->openLock("\0media-retention-coordination");
        $lock = null;
        $temporaryPath = null;

        try {
            if (!flock($coordinationLock, LOCK_EX)) {
                throw new FileMenuRepositoryException('The repository could not be locked for media coordination.');
            }
            $lock = $this->openLock($menuId);
            if (!flock($lock, LOCK_EX)) {
                throw new FileMenuRepositoryException('The menu could not be locked for writing.');
            }

            $targetPath = $this->dataPath($menuId);
            if (is_link($targetPath)) {
                throw new FileMenuRepositoryException('The existing menu data file is unsafe.');
            }
            $targetExists = @lstat($targetPath) !== false;

            if ($expectedRevision === null) {
                if ($targetExists) {
                    throw new MenuConcurrencyException();
                }
                $nextRevision = 1;
            } else {
                if (!$targetExists) {
                    throw new MenuConcurrencyException();
                }

                // Compare and replace while holding the same per-menu exclusive lock.
                $current = $this->readStoredMenu($targetPath, $menuId);
                if ($current->revision() !== $expectedRevision || $expectedRevision === PHP_INT_MAX) {
                    throw new MenuConcurrencyException();
                }
                $nextRevision = $expectedRevision + 1;
            }

            $this->refreshMediaRetentionState($this->nowTimestamp());

            try {
                $payload = json_encode(
                    [
                        'schema_version' => 2,
                        'revision' => $nextRevision,
                        'menu' => $this->encodeMenu($menu),
                    ],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
                ) . "\n";
            } catch (JsonException $exception) {
                throw new FileMenuRepositoryException('The menu data could not be encoded.', 0, $exception);
            }

            $temporaryPath = $this->directoryPath(
                '.' . hash('sha256', $menuId) . '.' . bin2hex(random_bytes(16)) . '.tmp'
            );
            $stream = @fopen($temporaryPath, 'xb');
            if ($stream === false) {
                throw new FileMenuRepositoryException('A temporary menu data file could not be created.');
            }

            try {
                if (!@chmod($temporaryPath, 0600)) {
                    throw new FileMenuRepositoryException('The temporary menu data file permissions could not be secured.');
                }
                $this->writeAll($stream, $payload);
                if (!fflush($stream)) {
                    throw new FileMenuRepositoryException('The menu data could not be flushed.');
                }
            } finally {
                fclose($stream);
            }

            // Same-directory rename gives atomic visibility, not power-loss durability.
            if (!@rename($temporaryPath, $targetPath)) {
                throw new FileMenuRepositoryException('The menu data could not be committed.');
            }
            $temporaryPath = null;
            $this->refreshMediaRetentionState($this->nowTimestamp());
        } finally {
            if ($temporaryPath !== null && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            flock($coordinationLock, LOCK_UN);
            fclose($coordinationLock);
        }

        return $nextRevision;
    }



    public function registerMediaReference(string $reference, DateTimeImmutable $storedAt): void
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw new FileMenuRepositoryException('A media reference is required.');
        }

        $lock = $this->openLock("\0media-retention-coordination");
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileMenuRepositoryException('The repository could not be locked for media registration.');
            }

            $state = $this->readMediaRetentionState();
            $key = hash('sha256', $reference);
            $active = $this->scanActiveMediaReferences();
            $state['entries'][$key] = [
                'reference' => $reference,
                'retired_at' => isset($active[$key]) ? null : $storedAt->getTimestamp(),
            ];
            $this->writeMediaRetentionState($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param callable(string): void $deleteMedia
     */
    public function pruneUnreferencedMedia(
        callable $deleteMedia,
        DateTimeImmutable $now,
        int $retentionSeconds
    ): int {
        if ($retentionSeconds < 0) {
            throw new FileMenuRepositoryException('The media retention period is invalid.');
        }

        $lock = $this->openLock("\0media-retention-coordination");
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileMenuRepositoryException('The repository could not be locked for media cleanup.');
            }

            $state = $this->readMediaRetentionState();
            $active = $this->scanActiveMediaReferences();
            $nowTimestamp = $now->getTimestamp();
            $cutoff = $nowTimestamp - $retentionSeconds;
            $deleted = 0;

            foreach ($active as $key => $reference) {
                $state['entries'][$key] = [
                    'reference' => $reference,
                    'retired_at' => null,
                ];
            }

            foreach ($state['entries'] as $key => $entry) {
                if (isset($active[$key])) {
                    continue;
                }

                if ($entry['retired_at'] === null) {
                    $entry['retired_at'] = $nowTimestamp;
                    $state['entries'][$key] = $entry;
                    continue;
                }

                if ($entry['retired_at'] <= $cutoff) {
                    // Hold the repository-wide lock through deletion so a save
                    // or restore cannot revive the reference midway.
                    $deleteMedia($entry['reference']);
                    unset($state['entries'][$key]);
                    $deleted++;
                }
            }

            $this->writeMediaRetentionState($state);
            return $deleted;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function nowTimestamp(): int
    {
        $now = $this->clock === null ? new DateTimeImmutable('now') : $this->clock->now();
        return $now->getTimestamp();
    }

    private function refreshMediaRetentionState(int $now): void
    {
        $state = $this->readMediaRetentionState();
        $active = $this->scanActiveMediaReferences();

        foreach ($active as $key => $reference) {
            $state['entries'][$key] = [
                'reference' => $reference,
                'retired_at' => null,
            ];
        }

        foreach ($state['entries'] as $key => $entry) {
            if (!isset($active[$key]) && $entry['retired_at'] === null) {
                $entry['retired_at'] = $now;
                $state['entries'][$key] = $entry;
            }
        }

        $this->writeMediaRetentionState($state);
    }

    /** @return array<string, string> */
    private function scanActiveMediaReferences(): array
    {
        $active = [];
        foreach (glob($this->directoryPath('*.json')) ?: [] as $path) {
            $contents = $this->readMenuContentsForIndex($path);
            try {
                $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                throw new FileMenuRepositoryException('A stored menu could not be inspected for media references.', 0, $exception);
            }

            $menuId = is_array($document) && isset($document['menu']['id']) && is_string($document['menu']['id'])
                ? $document['menu']['id']
                : null;
            if ($menuId === null || $this->dataPath($menuId) !== $path) {
                throw new FileMenuRepositoryException('A stored menu has an invalid media-reference index identity.');
            }

            $snapshot = $this->readStoredMenu($path, $menuId);
            foreach ($snapshot->menu()->items() as $item) {
                $reference = $item->mediaReference();
                if ($reference !== null && trim($reference) !== '') {
                    $active[hash('sha256', $reference)] = $reference;
                }
            }
        }

        return $active;
    }

    private function readMenuContentsForIndex(string $path): string
    {
        if (is_link($path)) {
            throw new FileMenuRepositoryException('A stored menu is unsafe for media-reference inspection.');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FileMenuRepositoryException('A stored menu could not be inspected for media references.');
        }
        try {
            $opened = fstat($stream);
            $stat = $this->lstatPath($path);
            if (
                $opened === false || $stat === false
                || (($opened['mode'] & 0170000) !== 0100000)
                || (($opened['mode'] & 0777) !== 0600)
                || (($stat['mode'] & 0777) !== 0600)
                || $opened['nlink'] !== 1 || $stat['nlink'] !== 1
                || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
            ) {
                throw new FileMenuRepositoryException('A stored menu is unsafe for media-reference inspection.');
            }
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new FileMenuRepositoryException('A stored menu could not be inspected for media references.');
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{schema_version: int, entries: array<string, array{reference: string, retired_at: int|null}>}
     */
    private function readMediaRetentionState(): array
    {
        $path = $this->directoryPath('media-retention.state');
        clearstatcache(true, $path);
        if (@lstat($path) === false) {
            return ['schema_version' => 1, 'entries' => []];
        }
        if (is_link($path)) {
            throw new FileMenuRepositoryException('The media retention state file is unsafe.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FileMenuRepositoryException('The media retention state file could not be opened.');
        }

        try {
            $opened = fstat($stream);
            $stat = $this->lstatPath($path);
            if (
                $opened === false || $stat === false
                || (($opened['mode'] & 0170000) !== 0100000)
                || (($opened['mode'] & 0777) !== 0600)
                || (($stat['mode'] & 0777) !== 0600)
                || $opened['nlink'] !== 1 || $stat['nlink'] !== 1
                || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
            ) {
                throw new FileMenuRepositoryException('The media retention state file is unsafe.');
            }
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new FileMenuRepositoryException('The media retention state file could not be read.');
            }
        } finally {
            fclose($stream);
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data) || array_keys($data) !== ['schema_version', 'entries'] || $data['schema_version'] !== 1 || !is_array($data['entries'])) {
                throw new FileMenuRepositoryException('The media retention state structure is invalid.');
            }
            $entries = [];
            foreach ($data['entries'] as $key => $entry) {
                if (
                    !is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1
                    || !is_array($entry) || array_keys($entry) !== ['reference', 'retired_at']
                    || !is_string($entry['reference'])
                    || hash('sha256', $entry['reference']) !== $key
                    || ($entry['retired_at'] !== null && (!is_int($entry['retired_at']) || $entry['retired_at'] < 0))
                ) {
                    throw new FileMenuRepositoryException('The media retention state entry is invalid.');
                }
                $entries[$key] = $entry;
            }
            return ['schema_version' => 1, 'entries' => $entries];
        } catch (FileMenuRepositoryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new FileMenuRepositoryException('The media retention state file is invalid.', 0, $exception);
        }
    }

    /** @return array<string, int>|false */
    private function lstatPath(string $path)
    {
        return @lstat($path);
    }

    /**
     * @param array{schema_version: int, entries: array<string, array{reference: string, retired_at: int|null}>} $state
     */
    private function writeMediaRetentionState(array $state): void
    {
        $path = $this->directoryPath('media-retention.state');
        try {
            $payload = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        } catch (JsonException $exception) {
            throw new FileMenuRepositoryException('The media retention state could not be encoded.', 0, $exception);
        }

        $temporary = $this->directoryPath('.media-retention.' . bin2hex(random_bytes(16)) . '.tmp');
        $stream = @fopen($temporary, 'xb');
        if ($stream === false) {
            throw new FileMenuRepositoryException('A temporary media retention state file could not be created.');
        }

        try {
            if (!@chmod($temporary, 0600)) {
                throw new FileMenuRepositoryException('The media retention state permissions could not be secured.');
            }
            $offset = 0;
            $length = strlen($payload);
            while ($offset < $length) {
                $written = fwrite($stream, substr($payload, $offset));
                if ($written === false || $written === 0) {
                    throw new FileMenuRepositoryException('The media retention state could not be fully written.');
                }
                $offset += $written;
            }
            if (!fflush($stream)) {
                throw new FileMenuRepositoryException('The media retention state could not be flushed.');
            }
        } finally {
            fclose($stream);
        }

        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new FileMenuRepositoryException('The media retention state could not be committed.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeMenu(Menu $menu): array
    {
        $categories = [];
        foreach ($menu->categories() as $category) {
            $categories[] = [
                'id' => $category->id(),
                'menu_id' => $category->menuId(),
                'title' => $category->title(),
                'sort_order' => $category->sortOrder(),
                'active' => $category->isActive(),
            ];
        }

        $items = [];
        foreach ($menu->items() as $item) {
            $items[] = [
                'id' => $item->id(),
                'category_id' => $item->categoryId(),
                'title' => $item->title(),
                'description' => $item->description(),
                'price_toman' => $item->priceToman(),
                'available' => $item->isAvailable(),
                'active' => $item->isActive(),
                'sort_order' => $item->sortOrder(),
                'media_reference' => $item->mediaReference(),
            ];
        }

        return [
            'id' => $menu->id(),
            'title' => $menu->title(),
            'active' => $menu->isActive(),
            'categories' => $categories,
            'items' => $items,
        ];
    }

    private function readStoredMenu(string $path, string $expectedId): MenuRepositorySnapshot
    {
        if (is_link($path) || !is_file($path)) {
            throw new FileMenuRepositoryException('The stored menu data file is unsafe or invalid.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FileMenuRepositoryException('The stored menu data could not be opened.');
        }

        try {
            $openedStat = fstat($stream);
            $pathStat = @lstat($path);
            if (
                $openedStat === false
                || $pathStat === false
                || (($openedStat['mode'] & 0170000) !== 0100000)
                || (($openedStat['mode'] & 0777) !== 0600)
                || (($pathStat['mode'] & 0777) !== 0600)
                || $openedStat['nlink'] !== 1
                || $pathStat['nlink'] !== 1
                || $openedStat['ino'] !== $pathStat['ino']
                || $openedStat['dev'] !== $pathStat['dev']
            ) {
                throw new FileMenuRepositoryException('The stored menu data file changed unexpectedly.');
            }

            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new FileMenuRepositoryException('The stored menu data could not be read.');
            }
        } finally {
            fclose($stream);
        }

        try {
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($document) || !isset($document['schema_version'])) {
                throw new FileMenuRepositoryException('The stored menu structure is invalid.');
            }
            if ($document['schema_version'] === 1) {
                $this->assertExactKeys($document, ['schema_version', 'menu']);
                // Existing schema-v1 menus predate revisions and begin at revision 1.
                $revision = 1;
            } elseif ($document['schema_version'] === 2) {
                $this->assertExactKeys($document, ['schema_version', 'revision', 'menu']);
                if (!is_int($document['revision']) || $document['revision'] < 1) {
                    throw new FileMenuRepositoryException('The stored menu revision is invalid.');
                }
                $revision = $document['revision'];
            } else {
                throw new FileMenuRepositoryException('The stored menu schema version is unsupported.');
            }

            $data = $document['menu'];
            $this->assertExactKeys($data, ['id', 'title', 'active', 'categories', 'items']);

            $id = $this->stringValue($data['id']);
            if ($id !== $expectedId) {
                throw new FileMenuRepositoryException('The stored menu identifier does not match.');
            }

            $categoriesData = $this->listValue($data['categories']);
            $categories = [];
            foreach ($categoriesData as $categoryData) {
                $this->assertExactKeys(
                    $categoryData,
                    ['id', 'menu_id', 'title', 'sort_order', 'active']
                );
                $categories[] = new Category(
                    $this->stringValue($categoryData['id']),
                    $this->stringValue($categoryData['menu_id']),
                    $this->stringValue($categoryData['title']),
                    $this->integerValue($categoryData['sort_order']),
                    $this->booleanValue($categoryData['active'])
                );
            }

            $itemsData = $this->listValue($data['items']);
            $items = [];
            foreach ($itemsData as $itemData) {
                $this->assertExactKeys(
                    $itemData,
                    [
                        'id',
                        'category_id',
                        'title',
                        'description',
                        'price_toman',
                        'available',
                        'active',
                        'sort_order',
                        'media_reference',
                    ]
                );
                $items[] = new MenuItem(
                    $this->stringValue($itemData['id']),
                    $this->stringValue($itemData['category_id']),
                    $this->stringValue($itemData['title']),
                    $this->integerValue($itemData['price_toman']),
                    $this->nullableStringValue($itemData['description']),
                    $this->booleanValue($itemData['available']),
                    $this->integerValue($itemData['sort_order']),
                    $this->nullableStringValue($itemData['media_reference']),
                    $this->booleanValue($itemData['active'])
                );
            }

            return new MenuRepositorySnapshot(
                new Menu(
                    $id,
                    $this->stringValue($data['title']),
                    $this->booleanValue($data['active']),
                    $categories,
                    $items
                ),
                $revision
            );
        } catch (FileMenuRepositoryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new FileMenuRepositoryException('The stored menu data is invalid.', 0, $exception);
        }
    }

    /**
     * @param mixed $value
     * @param string[] $keys
     */
    private function assertExactKeys($value, array $keys): void
    {
        if (!is_array($value)) {
            throw new FileMenuRepositoryException('The stored menu structure is invalid.');
        }

        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            throw new FileMenuRepositoryException('The stored menu structure is incomplete or unsupported.');
        }
    }

    /**
     * @param mixed $value
     * @return array<int, mixed>
     */
    private function listValue($value): array
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new FileMenuRepositoryException('The stored menu collection is invalid.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function stringValue($value): string
    {
        if (!is_string($value)) {
            throw new FileMenuRepositoryException('The stored menu contains an invalid text value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function nullableStringValue($value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new FileMenuRepositoryException('The stored menu contains an invalid optional text value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function integerValue($value): int
    {
        if (!is_int($value)) {
            throw new FileMenuRepositoryException('The stored menu contains an invalid integer value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function booleanValue($value): bool
    {
        if (!is_bool($value)) {
            throw new FileMenuRepositoryException('The stored menu contains an invalid boolean value.');
        }
        return $value;
    }

    /** @return resource */
    private function openLock(string $menuId)
    {
        $path = $this->directoryPath(hash('sha256', $menuId) . '.lock');
        clearstatcache(true, $path);
        $existingStat = @lstat($path);
        if (
            is_link($path)
            || ($existingStat !== false && (
                (($existingStat['mode'] & 0170000) !== 0100000)
                || $existingStat['nlink'] !== 1
            ))
        ) {
            throw new FileMenuRepositoryException('The menu lock file is unsafe.');
        }

        $stream = @fopen($path, 'c+b');
        if ($stream === false) {
            throw new FileMenuRepositoryException('The menu lock file could not be opened.');
        }

        // Verify link count and opened-path identity before chmod: chmod on
        // a hard link would otherwise change the linked file's permissions.
        $openedStat = fstat($stream);
        $pathStat = @lstat($path);
        if (
            $openedStat === false
            || $pathStat === false
            || (($openedStat['mode'] & 0170000) !== 0100000)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || $openedStat['ino'] !== $pathStat['ino']
            || $openedStat['dev'] !== $pathStat['dev']
            || $openedStat['nlink'] !== 1
            || $pathStat['nlink'] !== 1
        ) {
            fclose($stream);
            throw new FileMenuRepositoryException('The menu lock file is unsafe.');
        }

        if (!@chmod($path, 0600)) {
            fclose($stream);
            throw new FileMenuRepositoryException('The menu lock file permissions could not be secured.');
        }
        clearstatcache(true, $path);
        $securedStat = fstat($stream);
        $securedPathStat = @lstat($path);
        if (
            $securedStat === false
            || $securedPathStat === false
            || (($securedStat['mode'] & 0170000) !== 0100000)
            || (($securedPathStat['mode'] & 0170000) !== 0100000)
            || $securedStat['ino'] !== $openedStat['ino']
            || $securedStat['dev'] !== $openedStat['dev']
            || $securedPathStat['ino'] !== $openedStat['ino']
            || $securedPathStat['dev'] !== $openedStat['dev']
            || $securedStat['nlink'] !== 1
            || $securedPathStat['nlink'] !== 1
            || (($securedPathStat['mode'] & 0777) !== 0600)
        ) {
            fclose($stream);
            throw new FileMenuRepositoryException('The menu lock file changed while securing its permissions.');
        }

        return $stream;
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $length = strlen($contents);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new FileMenuRepositoryException('The menu data could not be fully written.');
            }
            $offset += $written;
        }
    }

    private function dataPath(string $menuId): string
    {
        return $this->directoryPath(hash('sha256', $menuId) . '.json');
    }

    private function directoryPath(string $filename): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $filename;
    }
}
