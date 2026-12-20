<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Infrastructure\Filesystem;

use DateTimeImmutable;
use MenuMania\FreeCore\Application\MediaRetentionCleanup;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMediaStorage;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMediaStorageException;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuRepository;
use PHPUnit\Framework\TestCase;

final class FileMediaStorageTest extends TestCase
{
    private string $directory;
    private FileMediaStorage $storage;

    protected function setUp(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'menumania-media-');
        if ($temporary === false) {
            self::fail('Unable to allocate a temporary test path.');
        }
        unlink($temporary);
        if (!mkdir($temporary, 0700)) {
            self::fail('Unable to create the temporary media directory.');
        }

        $this->directory = $temporary;
        $this->storage = new FileMediaStorage(
            $this->directory,
            new SequenceMediaIdGenerator(),
            4096,
            ['image/png']
        );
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

    public function testStoresAndRetrievesExactBytesUsingOpaqueHashedPaths(): void
    {
        $bytes = $this->png();
        $reference = $this->storage->store($bytes, 'image/png');

        self::assertSame('media/opaque:1', $reference);
        self::assertSame($bytes, $this->storage->retrieve($reference));
        self::assertFileExists($this->mediaPath($reference));
        self::assertFileExists($this->lockPath($reference));
        self::assertSame(0600, fileperms($this->mediaPath($reference)) & 0777);
        self::assertStringNotContainsString($reference, basename($this->mediaPath($reference)));
    }

    public function testReturnsNullForMissingReference(): void
    {
        self::assertNull($this->storage->retrieve('missing/reference'));
    }

    public function testRejectsEmptyOrOversizedContent(): void
    {
        try {
            $this->storage->store('', 'image/png');
            self::fail('Empty media must be rejected.');
        } catch (FileMediaStorageException $exception) {
            self::assertStringContainsString('size', $exception->getMessage());
        }

        $smallLimit = new FileMediaStorage(
            $this->directory,
            new FixedMediaIdGenerator('too-large'),
            8,
            ['image/png']
        );
        $this->expectException(FileMediaStorageException::class);
        $smallLimit->store($this->png(), 'image/png');
    }

    public function testRejectsDisallowedMimeTypeAndDeclaredTypeMismatch(): void
    {
        $this->expectException(FileMediaStorageException::class);
        $this->storage->store($this->png(), 'image/jpeg');
    }

    public function testRejectsNonImageBytesEvenWhenImageMimeTypeIsDeclared(): void
    {
        $this->expectException(FileMediaStorageException::class);
        $this->storage->store('plain text is not an image', 'image/png');
    }

    public function testDoesNotOverwriteExistingReference(): void
    {
        $first = $this->storage->store($this->png(), 'image/png');
        $before = file_get_contents($this->mediaPath($first));
        $duplicate = new FileMediaStorage(
            $this->directory,
            new FixedMediaIdGenerator($first),
            4096,
            ['image/png']
        );

        try {
            $duplicate->store($this->png(), 'image/png');
            self::fail('Duplicate references must be rejected.');
        } catch (FileMediaStorageException $exception) {
            self::assertSame('A media object with this reference already exists.', $exception->getMessage());
        }

        self::assertSame($before, file_get_contents($this->mediaPath($first)));
    }

    public function testDeleteRemovesMediaAndIsIdempotent(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        $this->storage->delete($reference);
        self::assertNull($this->storage->retrieve($reference));

        $this->storage->delete($reference);
        self::assertNull($this->storage->retrieve($reference));
    }

    public function testRejectsSymbolicLinkMediaFile(): void
    {
        $reference = 'media/symlink';
        $outside = tempnam(sys_get_temp_dir(), 'menumania-media-outside-');
        if ($outside === false) {
            self::fail('Unable to create outside test file.');
        }
        file_put_contents($outside, $this->png());
        if (!symlink($outside, $this->mediaPath($reference))) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileMediaStorageException::class);
            $this->storage->retrieve($reference);
        } finally {
            unlink($this->mediaPath($reference));
            unlink($outside);
        }
    }

    public function testRejectsSymbolicLinkLockFile(): void
    {
        $reference = 'media/lock-symlink';
        $outside = tempnam(sys_get_temp_dir(), 'menumania-media-lock-');
        if ($outside === false) {
            self::fail('Unable to create outside lock file.');
        }
        if (!symlink($outside, $this->lockPath($reference))) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileMediaStorageException::class);
            $this->storage->retrieve($reference);
        } finally {
            unlink($this->lockPath($reference));
            unlink($outside);
        }
    }

    public function testRejectsUnsafeDirectoryConfiguration(): void
    {
        $this->expectException(FileMediaStorageException::class);
        new FileMediaStorage(
            $this->directory . DIRECTORY_SEPARATOR . 'missing',
            new SequenceMediaIdGenerator(),
            4096,
            ['image/png']
        );
    }

    public function testFailsClosedWhenWriteLockCannotBeOpened(): void
    {
        $reference = 'media/blocked-write';
        self::assertTrue(mkdir($this->lockPath($reference)));

        try {
            $storage = new FileMediaStorage(
                $this->directory,
                new FixedMediaIdGenerator($reference),
                4096,
                ['image/png']
            );

            $this->expectException(FileMediaStorageException::class);
            $storage->store($this->png(), 'image/png');
        } finally {
            rmdir($this->lockPath($reference));
        }
    }

    public function testRejectsCorruptedStoredContentDuringRead(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        self::assertNotFalse(file_put_contents($this->mediaPath($reference), 'corrupted media bytes'));

        $this->expectException(FileMediaStorageException::class);
        $this->storage->retrieve($reference);
    }

    public function testRejectsStoredMediaThatExceedsReadLimit(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        self::assertNotFalse(file_put_contents(
            $this->mediaPath($reference),
            str_repeat('x', 4097)
        ));

        $this->expectException(FileMediaStorageException::class);
        $this->storage->retrieve($reference);
    }

    public function testRejectsStoredMediaWithPermissivePermissions(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        chmod($this->mediaPath($reference), 0644);

        $this->expectException(FileMediaStorageException::class);
        $this->storage->retrieve($reference);
    }

    public function testRejectsHardLinkedMediaFile(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        $outside = tempnam(sys_get_temp_dir(), 'menumania-media-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($this->mediaPath($reference), $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            $this->expectException(FileMediaStorageException::class);
            $this->storage->retrieve($reference);
        } finally {
            unlink($outside);
        }
    }

    public function testRejectsHardLinkedMediaLockBeforeChangingLinkedFilePermissions(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        $lockPath = $this->lockPath($reference);
        chmod($lockPath, 0644);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-media-lock-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($lockPath, $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            try {
                $this->storage->retrieve($reference);
                self::fail('A hard-linked media lock must be rejected.');
            } catch (FileMediaStorageException $exception) {
                self::assertStringContainsString('lock file is unsafe', $exception->getMessage());
            }
            self::assertSame(0644, fileperms($outside) & 0777);
        } finally {
            unlink($outside);
        }
    }

    public function testDeleteRejectsMediaWithPermissivePermissions(): void
    {
        $reference = $this->storage->store($this->png(), 'image/png');
        chmod($this->mediaPath($reference), 0644);

        $this->expectException(FileMediaStorageException::class);
        $this->storage->delete($reference);
    }


    public function testUnattachedUploadsAreRetainedForSevenDaysFromStorageTime(): void
    {
        $clock = new MediaStorageRetentionClock(new DateTimeImmutable('2026-03-01T00:00:00+00:00'));
        $repository = new FileMenuRepository($this->directory, $clock);
        $storage = new FileMediaStorage(
            $this->directory,
            new SequenceMediaIdGenerator(),
            4096,
            ['image/png'],
            $repository,
            $clock
        );
        $reference = $storage->store($this->png(), 'image/png');

        $clock->set(new DateTimeImmutable('2026-03-07T23:59:59+00:00'));
        $cleanup = new MediaRetentionCleanup($repository, $storage, $clock);
        self::assertSame(0, $cleanup->run());
        self::assertSame($this->png(), $storage->retrieve($reference));

        $clock->set(new DateTimeImmutable('2026-03-08T00:00:00+00:00'));
        self::assertSame(1, $cleanup->run());
        self::assertNull($storage->retrieve($reference));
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

    private function mediaPath(string $reference): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $reference) . '.media';
    }

    private function lockPath(string $reference): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $reference) . '.lock';
    }
}

final class SequenceMediaIdGenerator implements IdGenerator
{
    private int $next = 1;

    public function generate(): string
    {
        return 'media/opaque:' . $this->next++;
    }
}

final class FixedMediaIdGenerator implements IdGenerator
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

final class MediaStorageRetentionClock implements Clock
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
