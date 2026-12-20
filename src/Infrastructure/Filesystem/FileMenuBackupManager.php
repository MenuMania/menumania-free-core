<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Infrastructure\Filesystem;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\MenuRepository;
use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\Menu;
use MenuMania\FreeCore\Domain\MenuItem;
use Throwable;

/**
 * Creates and restores integrity-checked backups of individual Menu aggregates.
 *
 * The backup directory must be private, separately provisioned and outside
 * the public web root. This class does not provide whole-store snapshots.
 */
final class FileMenuBackupManager
{
    private MenuRepository $menus;
    private IdGenerator $ids;
    private string $directory;

    public function __construct(MenuRepository $menus, IdGenerator $ids, string $directory)
    {
        if ($directory === '' || is_link($directory)) {
            throw new FileMenuBackupException('The backup directory is invalid.');
        }

        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new FileMenuBackupException('The backup directory is unavailable.');
        }

        $this->menus = $menus;
        $this->ids = $ids;
        $this->directory = $resolved === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : rtrim($resolved, DIRECTORY_SEPARATOR);
    }

    /**
     * Create an immutable backup of one menu and return its opaque backup ID.
     */
    public function createBackup(string $menuId): string
    {
        $snapshot = $this->menus->findSnapshotById($menuId);
        $menu = $snapshot === null ? null : $snapshot->menu();
        if ($menu === null) {
            throw new FileMenuBackupException('The requested menu does not exist.');
        }

        $backupId = trim($this->ids->generate());
        if ($backupId === '') {
            throw new FileMenuBackupException('The backup identifier is invalid.');
        }

        $menuData = $this->encodeMenu($menu);
        $menuJson = $this->encodeJson($menuData, 'The menu backup payload could not be encoded.');
        $checksum = hash('sha256', $menuJson);
        $createdAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.u\Z');

        $document = [
            'format_version' => 1,
            'backup_id' => $backupId,
            'created_at' => $createdAt,
            'menu' => $menuData,
            'checksum' => $checksum,
        ];
        $contents = $this->encodeJson(
            $document,
            'The menu backup document could not be encoded.'
        ) . "\n";

        $lock = $this->openLock($backupId);
        $temporaryPath = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileMenuBackupException('The backup could not be locked for writing.');
            }

            $targetPath = $this->backupPath($backupId);
            if (is_link($targetPath) || file_exists($targetPath)) {
                throw new FileMenuBackupException('A backup with this identifier already exists.');
            }

            $temporaryPath = $this->directoryPath(
                '.' . hash('sha256', $backupId) . '.' . bin2hex(random_bytes(16)) . '.tmp'
            );
            $stream = @fopen($temporaryPath, 'xb');
            if ($stream === false) {
                throw new FileMenuBackupException('A temporary backup file could not be created.');
            }

            try {
                if (!@chmod($temporaryPath, 0600)) {
                    throw new FileMenuBackupException('The temporary backup file permissions could not be secured.');
                }
                $this->writeAll($stream, $contents);
                if (!fflush($stream)) {
                    throw new FileMenuBackupException('The backup data could not be flushed.');
                }
            } finally {
                fclose($stream);
            }

            if (!@rename($temporaryPath, $targetPath)) {
                throw new FileMenuBackupException('The backup could not be committed.');
            }
            $temporaryPath = null;
        } finally {
            if ($temporaryPath !== null && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $backupId;
    }

    /**
     * Fully validates a backup and returns its metadata without changing data.
     */
    public function inspect(string $backupId): FileMenuBackupInfo
    {
        [, $info] = $this->readBackup($backupId);
        return $info;
    }

    /**
     * Validate the complete backup before atomically saving its Menu aggregate.
     */
    public function restore(string $backupId): void
    {
        [$menu] = $this->readBackup($backupId);
        $current = $this->menus->findSnapshotById($menu->id());
        $this->menus->save($menu, $current === null ? null : $current->revision());
    }

    /**
     * @return array{0: Menu, 1: FileMenuBackupInfo}
     */
    private function readBackup(string $backupId): array
    {
        $backupId = trim($backupId);
        if ($backupId === '') {
            throw new FileMenuBackupException('A backup identifier is required.');
        }

        $lock = $this->openLock($backupId);
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new FileMenuBackupException('The backup could not be locked for reading.');
            }

            $path = $this->backupPath($backupId);
            if (!file_exists($path) && !is_link($path)) {
                throw new FileMenuBackupException('The requested backup does not exist.');
            }
            if (is_link($path) || !is_file($path)) {
                throw new FileMenuBackupException('The backup file is unsafe or invalid.');
            }

            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                throw new FileMenuBackupException('The backup file could not be opened.');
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
                    throw new FileMenuBackupException('The backup file changed unexpectedly.');
                }

                $contents = stream_get_contents($stream);
                if ($contents === false) {
                    throw new FileMenuBackupException('The backup file could not be read.');
                }
            } finally {
                fclose($stream);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        try {
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $this->assertExactKeys(
                $document,
                ['format_version', 'backup_id', 'created_at', 'menu', 'checksum']
            );

            if (!is_int($document['format_version']) || $document['format_version'] !== 1) {
                throw new FileMenuBackupException('The backup format version is unsupported.');
            }
            if (!is_string($document['backup_id']) || $document['backup_id'] !== $backupId) {
                throw new FileMenuBackupException('The backup identifier does not match.');
            }
            $createdAt = $this->stringValue($document['created_at']);
            if (
                preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', $createdAt) !== 1
            ) {
                throw new FileMenuBackupException('The backup timestamp is invalid.');
            }
            $checksum = $this->stringValue($document['checksum']);
            if (preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
                throw new FileMenuBackupException('The backup checksum is invalid.');
            }

            $data = $document['menu'];
            $this->assertExactKeys($data, ['id', 'title', 'active', 'categories', 'items']);
            $menu = $this->decodeMenu($data);
            $canonicalPayload = $this->encodeJson(
                $this->encodeMenu($menu),
                'The backup payload could not be encoded.'
            );
            if (!hash_equals($checksum, hash('sha256', $canonicalPayload))) {
                throw new FileMenuBackupException('The backup checksum does not match.');
            }

            return [
                $menu,
                new FileMenuBackupInfo($backupId, $menu->id(), $createdAt, $checksum),
            ];
        } catch (FileMenuBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new FileMenuBackupException('The backup data is invalid.', 0, $exception);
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

    /** @param array<string, mixed> $data */
    private function decodeMenu(array $data): Menu
    {
        $categories = [];
        foreach ($this->listValue($data['categories']) as $categoryData) {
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

        $items = [];
        foreach ($this->listValue($data['items']) as $itemData) {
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

        return new Menu(
            $this->stringValue($data['id']),
            $this->stringValue($data['title']),
            $this->booleanValue($data['active']),
            $categories,
            $items
        );
    }

    /**
     * @param mixed $value
     * @param string[] $keys
     */
    private function assertExactKeys($value, array $keys): void
    {
        if (!is_array($value)) {
            throw new FileMenuBackupException('The backup structure is invalid.');
        }

        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            throw new FileMenuBackupException('The backup structure is incomplete or unsupported.');
        }
    }

    /**
     * @param mixed $value
     * @return array<int, mixed>
     */
    private function listValue($value): array
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new FileMenuBackupException('The backup collection is invalid.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function stringValue($value): string
    {
        if (!is_string($value)) {
            throw new FileMenuBackupException('The backup contains an invalid text value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function nullableStringValue($value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new FileMenuBackupException('The backup contains an invalid optional text value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function integerValue($value): int
    {
        if (!is_int($value)) {
            throw new FileMenuBackupException('The backup contains an invalid integer value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function booleanValue($value): bool
    {
        if (!is_bool($value)) {
            throw new FileMenuBackupException('The backup contains an invalid boolean value.');
        }
        return $value;
    }

    /** @param mixed $value */
    private function encodeJson($value, string $errorMessage): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $exception) {
            throw new FileMenuBackupException($errorMessage, 0, $exception);
        }
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $length = strlen($contents);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new FileMenuBackupException('The backup data could not be fully written.');
            }
            $offset += $written;
        }
    }

    /** @return resource */
    private function openLock(string $backupId)
    {
        $path = $this->directoryPath(hash('sha256', $backupId) . '.lock');
        clearstatcache(true, $path);
        $existingStat = @lstat($path);
        if (
            is_link($path)
            || ($existingStat !== false && (
                (($existingStat['mode'] & 0170000) !== 0100000)
                || $existingStat['nlink'] !== 1
            ))
        ) {
            throw new FileMenuBackupException('The backup lock file is unsafe.');
        }

        $stream = @fopen($path, 'c+b');
        if ($stream === false) {
            throw new FileMenuBackupException('The backup lock file could not be opened.');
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
            || is_link($path)
        ) {
            fclose($stream);
            throw new FileMenuBackupException('The backup lock file is unsafe.');
        }

        if (!@chmod($path, 0600)) {
            fclose($stream);
            throw new FileMenuBackupException('The backup lock file permissions could not be secured.');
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
            || is_link($path)
        ) {
            fclose($stream);
            throw new FileMenuBackupException('The backup lock file changed while securing its permissions.');
        }

        return $stream;
    }

    private function backupPath(string $backupId): string
    {
        return $this->directoryPath(hash('sha256', $backupId) . '.json');
    }

    private function directoryPath(string $filename): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $filename;
    }
}
