<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\BackupService;
use formflow\BackupVerifier;
use formflow\Tests\Fakes\FakeMailSender;
use PDO;
use PharData;
use PHPUnit\Framework\TestCase;

final class BackupVerifierTest extends TestCase
{
    private string $directory;
    private string $root;
    private string $backups;
    private string $database;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/formflow-verify-' . bin2hex(random_bytes(8));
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
        $pdo->exec("INSERT INTO submissions (value) VALUES ('a'), ('b')");
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    private function backup(string $name): string
    {
        $path = $this->backups . '/' . $name;
        (new BackupService())->create($this->root, $path, $this->database);

        return $path;
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function rewriteManifest(string $archivePath, callable $change): void
    {
        $archive = new PharData($archivePath);
        $manifest = json_decode($archive['manifest.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $archive['manifest.json'] = json_encode($change($manifest), JSON_THROW_ON_ERROR);
    }

    public function testVerifiesNewestBackupComparesRowCountsAndRecordsResult(): void
    {
        $older = $this->backup('formflow-20260101-000000-aaaaaaaaaaaa.tar');
        touch($older, time() - 100);
        (new PDO('sqlite:' . $this->database))->exec("INSERT INTO submissions (value) VALUES ('c')");
        $newest = $this->backup('formflow-20260102-000000-bbbbbbbbbbbb.tar');

        $result = (new BackupVerifier($this->root, $this->backups))->verify();

        self::assertTrue($result['ok']);
        self::assertSame(basename($newest), $result['archive']);
        self::assertSame('ok', $result['integrity']);
        self::assertSame(['submissions' => ['expected' => 3, 'restored' => 3]], $result['tables']);
        self::assertNull($result['error']);
        $recorded = json_decode((string) file_get_contents($this->root . '/storage/runtime/backup-verification.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($result['ok'], $recorded['ok']);
        self::assertSame($result['tables'], $recorded['tables']);
        self::assertSame([], glob($this->root . '/storage/runtime/backup-verify-work/*') ?: []);
    }

    public function testRowCountMismatchFailsAndAlertsOnceThenRecovers(): void
    {
        $archivePath = $this->backup('formflow-20260101-000000-aaaaaaaaaaaa.tar');
        $this->rewriteManifest($archivePath, static function (array $manifest): array {
            $manifest['tables']['submissions'] = 99;

            return $manifest;
        });

        $sender = new FakeMailSender();
        $notifier = BackupVerifier::alertNotifier($sender, $this->root);
        $verifier = new BackupVerifier($this->root, $this->backups, $notifier, 'owner@example.com');

        $result = $verifier->verify();
        self::assertFalse($result['ok']);
        self::assertStringContainsString('submissions', (string) $result['error']);
        self::assertCount(1, $sender->sentMessages);
        self::assertSame('FormFlow backup verification failed', $sender->sentMessages[0]['subject']);
        self::assertStringNotContainsString('private', json_encode($sender->sentMessages, JSON_THROW_ON_ERROR));

        $verifier->verify();
        self::assertCount(1, $sender->sentMessages, 'Repeated identical failure is deduplicated.');

        unlink($archivePath);
        $this->backup('formflow-20260102-000000-bbbbbbbbbbbb.tar');
        self::assertTrue($verifier->verify()['ok']);
        self::assertCount(2, $sender->sentMessages);
        self::assertSame('FormFlow backup verification recovered', $sender->sentMessages[1]['subject']);
    }

    public function testCorruptArchiveFailsWithoutThrowing(): void
    {
        file_put_contents($this->backups . '/formflow-20260101-000000-aaaaaaaaaaaa.tar', 'not a tar archive');

        $result = (new BackupVerifier($this->root, $this->backups))->verify();

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertFileExists($this->root . '/storage/runtime/backup-verification.json');
    }

    public function testNoBackupFails(): void
    {
        $result = (new BackupVerifier($this->root, $this->backups))->verify();

        self::assertFalse($result['ok']);
        self::assertNull($result['archive']);
        self::assertSame('No backup archive found.', $result['error']);
    }

    public function testNotificationFailureDoesNotLoseTheRecordedResult(): void
    {
        $sender = new FakeMailSender();
        $sender->shouldThrow = true;
        $verifier = new BackupVerifier($this->root, $this->backups, BackupVerifier::alertNotifier($sender, $this->root), 'owner@example.com');

        $result = $verifier->verify();

        self::assertFalse($result['ok']);
        self::assertSame('Simulated SMTP failure.', $result['notification_error']);
        self::assertFileExists($this->root . '/storage/runtime/backup-verification.json');
    }

    public function testBackupsWithoutRecordedCountsStillVerifyIntegrity(): void
    {
        $archivePath = $this->backup('formflow-20260101-000000-aaaaaaaaaaaa.tar');
        $this->rewriteManifest($archivePath, static function (array $manifest): array {
            unset($manifest['tables']);

            return $manifest;
        });

        $result = (new BackupVerifier($this->root, $this->backups))->verify();

        self::assertTrue($result['ok']);
        self::assertSame(['submissions' => ['expected' => null, 'restored' => 2]], $result['tables']);
    }
}
