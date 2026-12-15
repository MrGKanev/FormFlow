<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminBackupService;
use PHPUnit\Framework\TestCase;

final class AdminBackupServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/formflow-backup-service-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/storage', 0700, true);
        file_put_contents($this->root . '/outside.sqlite', 'outside');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testRelativeAndAbsolutePathsInsideStorageAreAllowed(): void
    {
        file_put_contents($this->root . '/storage/db.sqlite', 'x');
        $service = new AdminBackupService($this->root);

        self::assertSame($this->root . '/storage/db.sqlite', $service->databasePath('storage/db.sqlite'));
        self::assertSame($this->root . '/storage/db.sqlite', $service->databasePath($this->root . '/storage/db.sqlite'));
        self::assertSame($this->root . '/storage/new.sqlite', $service->databasePath('storage/new.sqlite'), 'a not yet existing file is still allowed');
    }

    public function testTraversalSiblingPrefixAndOutsidePathsAreRejected(): void
    {
        mkdir($this->root . '/storage-evil');
        file_put_contents($this->root . '/storage-evil/db.sqlite', 'x');
        $service = new AdminBackupService($this->root);

        foreach (['storage/../outside.sqlite', '../outside.sqlite', $this->root . '/outside.sqlite', $this->root . '/storage-evil/db.sqlite', '/etc/passwd', 'storage/missing-dir/db.sqlite'] as $path) {
            self::assertNull($service->databasePath($path), $path);
        }
    }

    public function testSymlinkInsideStorageCannotPointOutside(): void
    {
        symlink($this->root . '/outside.sqlite', $this->root . '/storage/link.sqlite');
        $service = new AdminBackupService($this->root);

        self::assertNull($service->databasePath('storage/link.sqlite'));
        $this->expectException(\RuntimeException::class);
        $service->snapshotDatabase('storage/link.sqlite');
    }

    public function testMissingStorageDirectoryRejectsEverything(): void
    {
        rmdir($this->root . '/storage');

        self::assertNull((new AdminBackupService($this->root))->databasePath('storage/db.sqlite'));
        mkdir($this->root . '/storage');
    }

    public function testSqliteHeaderDetection(): void
    {
        $service = new AdminBackupService($this->root);
        $pdo = new \PDO('sqlite:' . $this->root . '/storage/real.sqlite');
        $pdo->exec('CREATE TABLE t (id INTEGER)');
        unset($pdo);
        file_put_contents($this->root . '/storage/fake.sqlite', "SQLite format 3 but not really");

        self::assertTrue($service->isSqliteDatabase($this->root . '/storage/real.sqlite'));
        self::assertFalse($service->isSqliteDatabase($this->root . '/storage/fake.sqlite'));
        self::assertFalse($service->isSqliteDatabase($this->root . '/storage/missing.sqlite'));
    }
}
