<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExportFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/formflow-export-files-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testDirectoryIsCreatedPrivatelyAndRecursively(): void
    {
        ExportFiles::directory($this->root . '/a/b/c', $this->root);

        self::assertDirectoryExists($this->root . '/a/b/c');
        self::assertSame('0700', substr(sprintf('%o', fileperms($this->root . '/a/b/c')), -4));
    }

    public function testDirectoryRejectsSymlinkedComponent(): void
    {
        mkdir($this->root . '/target');
        symlink($this->root . '/target', $this->root . '/link');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Symlinks');
        ExportFiles::directory($this->root . '/link/inner', $this->root);
    }

    public function testRootBehindSymlinkIsAllowedIncludingItsAncestors(): void
    {
        mkdir($this->root . '/releases/r1', 0700, true);
        symlink($this->root . '/releases/r1', $this->root . '/current');

        ExportFiles::directory($this->root . '/current/storage/exports', $this->root . '/current');
        $path = ExportFiles::path($this->root . '/current/storage/exports', 'a/file.json', $this->root . '/current');

        self::assertDirectoryExists($this->root . '/releases/r1/storage/exports/a');
        self::assertSame($this->root . '/current/storage/exports/a/file.json', $path);
    }

    public function testSymlinkBelowTheRootIsRejectedEvenWhenRootIsSymlinked(): void
    {
        mkdir($this->root . '/releases/r1/storage', 0700, true);
        mkdir($this->root . '/elsewhere');
        symlink($this->root . '/releases/r1', $this->root . '/current');
        symlink($this->root . '/elsewhere', $this->root . '/releases/r1/storage/exports');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Symlinks');
        ExportFiles::directory($this->root . '/current/storage/exports/x', $this->root . '/current');
    }

    public function testPathRejectsSymlinkBetweenBoundaryAndRoot(): void
    {
        mkdir($this->root . '/app', 0700);
        mkdir($this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->root . '/app/storage');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Symlinks');
        ExportFiles::path($this->root . '/app/storage/exports', 'file.json', $this->root . '/app');
    }

    public function testDirectoryRejectsParentTraversalAndPathsOutsideTheRoot(): void
    {
        mkdir($this->root . '/app', 0700);
        foreach ([$this->root . '/app/../outside', $this->root . '/app/a/../../outside', $this->root . '/other', $this->root . '/application'] as $path) {
            try {
                ExportFiles::directory($path, $this->root . '/app');
                self::fail('Path outside the root accepted: ' . $path);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertDirectoryDoesNotExist($this->root . '/outside');
        self::assertDirectoryDoesNotExist($this->root . '/other');
        self::assertDirectoryDoesNotExist($this->root . '/application');
    }

    public function testExportVersionsWorkWhenApplicationRootIsSymlinkedButNotWhenStorageIs(): void
    {
        mkdir($this->root . '/releases/r1', 0700, true);
        symlink($this->root . '/releases/r1', $this->root . '/current');
        file_put_contents($this->root . '/data.csv', 'a,b');

        $id = (new \formflow\ExportVersions($this->root . '/current'))->save('contact', ['data.csv' => $this->root . '/data.csv'], 5);
        self::assertFileExists($this->root . '/releases/r1/storage/export-versions/' . hash('sha256', 'contact') . '/' . $id . '/manifest.json');

        mkdir($this->root . '/elsewhere');
        rename($this->root . '/releases/r1/storage/export-versions', $this->root . '/moved');
        symlink($this->root . '/elsewhere', $this->root . '/releases/r1/storage/export-versions');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Symlinks');
        (new \formflow\ExportVersions($this->root . '/current'))->save('contact', ['data.csv' => $this->root . '/data.csv'], 5);
    }

    public function testPathCreatesParentsAndReturnsFilePath(): void
    {
        $path = ExportFiles::path($this->root . '/out', 'dir/sub/file.json');

        self::assertSame($this->root . '/out/dir/sub/file.json', $path);
        self::assertDirectoryExists($this->root . '/out/dir/sub');
    }

    public function testPathRejectsTraversalSymlinkedFileAndDirectoryTarget(): void
    {
        foreach (['../escape.json', '/absolute.json', 'a/../../b.json'] as $relative) {
            try {
                ExportFiles::path($this->root . '/out', $relative);
                self::fail('Unsafe relative path accepted: ' . $relative);
            } catch (\InvalidArgumentException|RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        ExportFiles::directory($this->root . '/out', $this->root . '/out');
        file_put_contents($this->root . '/secret', 'x');
        symlink($this->root . '/secret', $this->root . '/out/linked.json');
        mkdir($this->root . '/out/folder.json');
        foreach (['linked.json', 'folder.json'] as $relative) {
            try {
                ExportFiles::path($this->root . '/out', $relative);
                self::fail('Unsafe target accepted: ' . $relative);
            } catch (RuntimeException $exception) {
                self::assertSame('Invalid export file path.', $exception->getMessage());
            }
        }
    }

    public function testWriteReplacesContentAtomicallyWithoutTemporaryLeftovers(): void
    {
        $path = $this->root . '/file.json';
        ExportFiles::write($path, 'one');
        ExportFiles::write($path, 'two');

        self::assertSame('two', file_get_contents($path));
        self::assertSame(['file.json'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testCopyReplacesDestinationAndKeepsSource(): void
    {
        file_put_contents($this->root . '/source', 'payload');
        file_put_contents($this->root . '/destination', 'old');

        ExportFiles::copy($this->root . '/source', $this->root . '/destination');

        self::assertSame('payload', file_get_contents($this->root . '/destination'));
        self::assertSame('payload', file_get_contents($this->root . '/source'));
        self::assertSame([], glob($this->root . '/.export-*') ?: []);
    }

    public function testCopyFailureCleansTemporaryFileAndKeepsDestination(): void
    {
        file_put_contents($this->root . '/destination', 'old');

        try {
            @ExportFiles::copy($this->root . '/missing-source', $this->root . '/destination');
            self::fail('Copying a missing file must fail.');
        } catch (RuntimeException) {
            self::assertSame('old', file_get_contents($this->root . '/destination'));
            self::assertSame([], glob($this->root . '/.export-*') ?: []);
        }
    }
}
