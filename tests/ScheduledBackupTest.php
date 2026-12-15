<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ScheduledBackup;
use formflow\WorkerHeartbeat;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduledBackupTest extends TestCase
{
    private string $directory;
    private string $root;
    private string $backups;
    private string $database;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/formflow-scheduled-' . bin2hex(random_bytes(8));
        $this->root = $this->directory . '/source';
        $this->backups = $this->directory . '/backups';
        mkdir($this->root . '/storage/uploads', 0700, true);
        mkdir($this->root . '/config', 0700, true);
        mkdir($this->backups, 0700);
        file_put_contents($this->root . '/.env', "SECRET=private\n");
        file_put_contents($this->root . '/config/forms.php', '<?php return [];');
        $this->database = $this->root . '/storage/submissions.sqlite';
        $pdo = new PDO('sqlite:' . $this->database);
        $pdo->exec('CREATE TABLE submissions (id INTEGER PRIMARY KEY, value TEXT)');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testCreatesVerifiedArchiveAndRecordsHeartbeat(): void
    {
        $result = (new ScheduledBackup($this->root, $this->backups))->run($this->database);

        self::assertTrue($result['created']);
        self::assertFileExists((string) $result['archive']);
        self::assertSame('completed', (new WorkerHeartbeat($this->root))->read('backup')['status']);
        self::assertSame([], glob($this->backups . '/.formflow-incomplete-*') ?: []);
        self::assertSame([], glob($this->root . '/storage/runtime/scheduled-backup-work/restore-*') ?: []);
    }

    public function testSkipsWhileLastSuccessIsInsideTheInterval(): void
    {
        $backup = new ScheduledBackup($this->root, $this->backups);
        self::assertTrue($backup->run($this->database)['created']);

        $second = $backup->run($this->database, 3600);

        self::assertFalse($second['created']);
        self::assertNull($second['archive']);
        self::assertCount(1, glob($this->backups . '/formflow-*.tar') ?: []);
    }

    public function testRunsAgainWhenIntervalHasElapsed(): void
    {
        $backup = new ScheduledBackup($this->root, $this->backups);
        $backup->run($this->database);
        $statusPath = $this->root . '/storage/runtime/backup-status.json';
        $status = json_decode((string) file_get_contents($statusPath), true, flags: JSON_THROW_ON_ERROR);
        $status['last_success'] = gmdate('c', time() - 7200);
        file_put_contents($statusPath, json_encode($status));

        self::assertTrue($backup->run($this->database, 3600)['created']);
        self::assertCount(2, glob($this->backups . '/formflow-*.tar') ?: []);
    }

    public function testRemovesOnlyItsOwnIncompleteArchivesAndWorkFiles(): void
    {
        $stale = $this->backups . '/.formflow-incomplete-' . str_repeat('a', 24) . '.tar';
        $foreign = $this->backups . '/.formflow-incomplete-not-ours.tar';
        $unrelated = $this->backups . '/keep.tar';
        file_put_contents($stale, 'x');
        file_put_contents($foreign, 'x');
        file_put_contents($unrelated, 'x');
        $work = $this->root . '/storage/runtime/scheduled-backup-work';
        mkdir($work . '/restore-' . str_repeat('b', 24), 0700, true);
        file_put_contents($work . '/restore-' . str_repeat('b', 24) . '/leftover', 'x');
        file_put_contents($work . '/formflow-snapshot-abc123', 'x');

        (new ScheduledBackup($this->root, $this->backups))->run($this->database);

        self::assertFileDoesNotExist($stale);
        self::assertFileExists($foreign);
        self::assertFileExists($unrelated);
        self::assertDirectoryDoesNotExist($work . '/restore-' . str_repeat('b', 24));
        self::assertFileDoesNotExist($work . '/formflow-snapshot-abc123');
    }

    public function testMissingBackupDirectoryFailsAndMarksHeartbeatFailed(): void
    {
        try {
            (new ScheduledBackup($this->root, $this->directory . '/missing'))->run($this->database);
            self::fail('A missing backup directory must fail.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Backup directory', $exception->getMessage());
        }

        self::assertSame('failed', (new WorkerHeartbeat($this->root))->read('backup')['status']);
    }

    public function testSymlinkedWorkDirectoryIsRejected(): void
    {
        mkdir($this->root . '/storage/runtime', 0770, true);
        mkdir($this->directory . '/elsewhere');
        symlink($this->directory . '/elsewhere', $this->root . '/storage/runtime/scheduled-backup-work');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('private backup work directory');
        (new ScheduledBackup($this->root, $this->backups))->run($this->database);
    }

    public function testFailedVerificationLeavesNoPublishedArchive(): void
    {
        // A missing database makes the snapshot fail before anything is published.
        try {
            (new ScheduledBackup($this->root, $this->backups))->run($this->directory . '/does-not-exist.sqlite');
            self::fail('A missing database must fail.');
        } catch (\Throwable) {
            self::assertSame([], glob($this->backups . '/*.tar') ?: []);
            self::assertSame([], glob($this->backups . '/.formflow-incomplete-*') ?: []);
        }
    }
}
