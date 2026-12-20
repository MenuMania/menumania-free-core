<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater\Infrastructure\Filesystem;

use MenuMania\FreeCore\Updater\Infrastructure\Filesystem\FileReleaseManager;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class FileReleaseManagerTest extends TestCase
{
    private string $root;
    private string $releases;
    private string $staging;
    private string $pointers;
    private FileReleaseManager $manager;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-release-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->releases = $this->root . '/releases';
        $this->staging = $this->root . '/staging';
        $this->pointers = $this->root . '/public';
        mkdir($this->releases, 0755);
        mkdir($this->staging, 0700);
        mkdir($this->pointers, 0755);
        $this->manager = new FileReleaseManager(
            $this->releases,
            $this->staging,
            $this->pointers . '/current'
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $directories = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($directories as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @chmod($item->getPathname(), 0700);
            } elseif (!$item->isLink()) {
                @chmod($item->getPathname(), 0600);
            }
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

    private function release(string $id): string
    {
        $stage = $this->manager->createStagingDirectory($id);
        file_put_contents($stage . '/release.txt', $id);
        chmod($stage . '/release.txt', 0600);
        return $this->manager->promoteStagingDirectory($stage, $id);
    }

    public function testPromotesPrivateStagingDirectoryToVersionedRelease(): void
    {
        $stage = $this->manager->createStagingDirectory('1.2.0');
        self::assertSame(0700, fileperms($stage) & 0777);
        file_put_contents($stage . '/app.php', 'release');
        chmod($stage . '/app.php', 0600);
        $release = $this->manager->promoteStagingDirectory($stage, '1.2.0');

        self::assertSame(realpath($this->releases . '/1.2.0'), $release);
        self::assertFileExists($release . '/app.php');
        self::assertSame(0555, fileperms($release) & 0777);
        self::assertSame(0444, fileperms($release . '/app.php') & 0777);
        self::assertDirectoryDoesNotExist($stage);
    }

    public function testAtomicallyActivatesAndSwitchesBetweenVersionedReleases(): void
    {
        $first = $this->release('1.0.0');
        $second = $this->release('2.0.0');

        self::assertNull($this->manager->activeRelease());
        $this->manager->activate($first);
        self::assertSame($first, $this->manager->activeRelease());
        self::assertTrue(is_link($this->pointers . '/current'));

        $this->manager->activate($second);
        self::assertSame($second, $this->manager->activeRelease());
        self::assertFileExists($first . '/release.txt');
        self::assertFileExists($second . '/release.txt');
    }


    public function testActiveReleaseRejectsTreeMadeWritableAfterActivation(): void
    {
        $release = $this->release('1.0.0');
        $this->manager->activate($release);
        chmod($release . '/release.txt', 0644);

        $this->expectException(UpdaterException::class);
        $this->manager->activeRelease();
    }

    public function testRestoresPreviousReleaseBySwitchingPointerBack(): void
    {
        $first = $this->release('1.0.0');
        $second = $this->release('2.0.0');
        $this->manager->activate($first);
        $this->manager->activate($second);
        $this->manager->activate($first);

        self::assertSame($first, $this->manager->activeRelease());
        self::assertDirectoryExists($second);
    }

    public function testDiscardsInactiveReleaseWithoutTouchingActiveRelease(): void
    {
        $active = $this->release('1.0.0');
        $abandoned = $this->release('2.0.0');
        $this->manager->activate($active);

        $this->manager->discardInactiveRelease('2.0.0');

        self::assertSame($active, $this->manager->activeRelease());
        self::assertDirectoryExists($active);
        self::assertDirectoryDoesNotExist($abandoned);
    }

    public function testRefusesToDiscardActiveRelease(): void
    {
        $active = $this->release('1.0.0');
        $this->manager->activate($active);

        $this->expectException(UpdaterException::class);
        $this->manager->discardInactiveRelease('1.0.0');
    }

    public function testRetriesCleanupAfterAnInterruptedPartialRemoval(): void
    {
        $active = $this->release('1.0.0');
        $abandoned = $this->release('2.0.0');
        $this->manager->activate($active);

        // Simulate a process stopping after the cleanup made the release
        // directory writable and removed one of its entries.
        chmod($abandoned, 0700);
        unlink($abandoned . '/release.txt');

        $this->manager->discardInactiveRelease('2.0.0');

        self::assertSame($active, $this->manager->activeRelease());
        self::assertDirectoryDoesNotExist($abandoned);
    }



    public function testDiscardsPrivateStagingTreeWithoutFollowingLinks(): void
    {
        $stage = $this->manager->createStagingDirectory('unused');
        mkdir($stage . '/nested', 0700);
        file_put_contents($stage . '/nested/file.txt', 'temporary');
        chmod($stage . '/nested/file.txt', 0600);

        $this->manager->discardStagingDirectory($stage);
        self::assertDirectoryDoesNotExist($stage);
    }

    public function testStagingCleanupRejectsSymlinkAndPreservesTarget(): void
    {
        $stage = $this->manager->createStagingDirectory('unsafe');
        $outside = $this->root . '/outside.txt';
        file_put_contents($outside, 'keep');
        if (!@symlink($outside, $stage . '/linked.txt')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        try {
            $this->manager->discardStagingDirectory($stage);
            self::fail('A staging symlink must not be followed or removed.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('link', $exception->getMessage());
        }

        self::assertFileExists($outside);
        self::assertDirectoryExists($stage);
    }

    public function testDiscardingMissingStagingDirectoryIsIdempotent(): void
    {
        $this->manager->discardStagingDirectory($this->staging . '/already-gone');
        self::assertDirectoryExists($this->staging);
    }

    public function testFindsExistingVersionedReleaseAndReturnsNullForMissing(): void
    {
        $release = $this->release('1.0.0');

        self::assertSame($release, $this->manager->findRelease('1.0.0'));
        self::assertNull($this->manager->findRelease('2.0.0'));
    }


    public function testFindReleaseRejectsWritableVersionedDirectory(): void
    {
        $path = $this->releases . '/writable';
        mkdir($path, 0700);
        file_put_contents($path . '/app.php', 'writable');
        chmod($path . '/app.php', 0600);

        $this->expectException(UpdaterException::class);
        $this->manager->findRelease('writable');
    }

    public function testFindReleaseRejectsSymlinkDirectory(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside, 0700);
        if (!@symlink($outside, $this->releases . '/linked')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        $this->manager->findRelease('linked');
    }

    public function testRejectsReleaseIdentifierTraversal(): void
    {
        $this->expectException(UpdaterException::class);
        $this->manager->createStagingDirectory('../outside');
    }

    public function testRejectsReleaseOutsideConfiguredRoot(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside, 0700);

        $this->expectException(UpdaterException::class);
        $this->manager->activate($outside);
    }


    public function testRejectsActivePointerThatEscapesReleaseRoot(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside, 0700);
        if (!@symlink($outside, $this->pointers . '/current')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        $this->manager->activeRelease();
    }

    public function testRejectsExistingNonSymlinkActivePointer(): void
    {
        file_put_contents($this->pointers . '/current', 'not a symlink');
        $release = $this->release('1.0.0');

        $this->expectException(UpdaterException::class);
        $this->manager->activate($release);
    }

    public function testRejectsExistingReleaseDirectoryWithoutOverwriting(): void
    {
        $stage = $this->manager->createStagingDirectory('1.0.0');
        $this->release('1.0.0');

        $this->expectException(UpdaterException::class);
        $this->manager->promoteStagingDirectory($stage, '1.0.0');
    }

    public function testRejectsSymlinkReleaseTarget(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside, 0700);
        if (!@symlink($outside, $this->releases . '/linked')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        $this->manager->activate($this->releases . '/linked');
    }


    public function testRejectsActivePointerInsideReleaseTree(): void
    {
        $this->expectException(UpdaterException::class);
        new FileReleaseManager(
            $this->releases,
            $this->staging,
            $this->releases . '/current'
        );
    }

    public function testRejectsNonPrivateStagingRoot(): void
    {
        chmod($this->staging, 0755);
        $this->expectException(UpdaterException::class);
        new FileReleaseManager($this->releases, $this->staging, $this->pointers . '/current');
    }
}
