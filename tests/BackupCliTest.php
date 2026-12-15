<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\Admin\AdminBackupService;
use formflow\OperationLock;
use formflow\SqliteFormRepository;
use formflow\SqliteSubmissionRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class BackupCliTest extends TestCase
{
    private string $directory;
    private string $root;
    private string $database;
    private SqliteFormRepository $forms;
    private SqliteSubmissionRepository $submissions;
    private int $submissionId;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/formflow-backup-cli-' . bin2hex(random_bytes(8));
        $this->root = $this->directory . '/source';
        mkdir($this->root . '/storage/uploads', 0700, true);
        mkdir($this->root . '/config', 0700, true);
        $this->database = $this->root . '/storage/submissions.sqlite';
        file_put_contents($this->root . '/.env', 'DATABASE_PATH="' . $this->database . '"' . "\nSECRET=private\n");
        file_put_contents($this->root . '/config/forms.php', '<?php return ["static" => ["name" => "Static form"]];');
        file_put_contents($this->root . '/storage/uploads/document.txt', 'attachment content');
        $this->forms = new SqliteFormRepository($this->database);
        $this->forms->create('contact', ['name' => 'Contact', 'recipient' => 'receiver@example.test']);
        $this->submissions = new SqliteSubmissionRepository($this->database);
        $this->submissionId = $this->submissions->create('contact', [
            'name' => 'Alice',
            'attachment' => ['type' => 'upload', 'stored_name' => 'document.txt', 'relative_path' => 'document.txt'],
        ], null);
    }

    protected function tearDown(): void
    {
        unset($this->forms, $this->submissions);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    /** @param list<string> $arguments
     *  @return array{exit:int,output:string,error:string}
     */
    private function runCli(array $arguments): array
    {
        $environment = getenv();
        unset($environment['DATABASE_PATH']);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/formflow', ...$arguments, '--root=' . $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['exit' => proc_close($process), 'output' => $output, 'error' => $error];
    }

    public function testCliRoundtripPreservesUsableApplicationData(): void
    {
        $archive = $this->directory . '/backup.tar';
        $target = $this->directory . '/restored';
        $created = $this->runCli(['backup:create', '--output=' . $archive]);
        self::assertSame(0, $created['exit'], $created['error']);
        $restored = $this->runCli(['backup:restore', '--input=' . $archive, '--target=' . $target]);
        self::assertSame(0, $restored['exit'], $restored['error']);
        $content = file_get_contents($target . '/.env');
        self::assertIsString($content);
        $variables = (new Dotenv())->parse($content);
        self::assertSame('storage/submissions.sqlite', $variables['DATABASE_PATH']);
        self::assertSame('private', $variables['SECRET']);
        $database = $target . '/' . $variables['DATABASE_PATH'];
        self::assertSame($this->forms->all(), (new SqliteFormRepository($database))->all());
        $repository = new SqliteSubmissionRepository($database, $target . '/storage/uploads');
        $submission = $repository->find($this->submissionId);
        self::assertNotNull($submission);
        self::assertSame($this->submissions->find($this->submissionId), $submission);
        $payload = json_decode($submission['payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('attachment content', file_get_contents($target . '/storage/uploads/' . $payload['attachment']['stored_name']));
        self::assertSame(['static' => ['name' => 'Static form']], require $target . '/config/forms.php');
        $repository->create('contact', ['name' => 'Bob'], null);
        self::assertSame(2, (new PDO('sqlite:' . $database))->query('SELECT count(*) FROM submissions')->fetchColumn());
    }

    public function testVerifyCommandReportsNewestBackupAndExitsNonZeroWithoutOne(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        $missing = $this->runCli(['backup:verify', '--directory=' . $directory]);
        self::assertSame(1, $missing['exit']);
        self::assertFalse(json_decode($missing['output'], true, flags: JSON_THROW_ON_ERROR)['ok']);

        self::assertSame(0, $this->runCli(['backup:scheduled', '--directory=' . $directory])['exit']);
        $verified = $this->runCli(['backup:verify', '--directory=' . $directory]);
        self::assertSame(0, $verified['exit'], $verified['error']);
        $result = json_decode($verified['output'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['ok']);
        self::assertSame('ok', $result['integrity']);
        self::assertArrayHasKey('submissions', $result['tables']);
    }

    public function testScheduledBackupIsVerifiedAndDoesNotRunTwiceWithinADay(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        $first = $this->runCli(['backup:scheduled', '--directory=' . $directory]);
        self::assertSame(0, $first['exit'], $first['error']);
        $result = json_decode($first['output'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['created']);
        self::assertFileExists($result['archive']);
        $status = json_decode((string) file_get_contents($this->root . '/storage/runtime/backup-status.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('completed', $status['status']);
        self::assertNotEmpty($status['last_success']);
        $second = $this->runCli(['backup:scheduled', '--directory=' . $directory]);
        self::assertSame(0, $second['exit'], $second['error']);
        self::assertFalse(json_decode($second['output'], true, flags: JSON_THROW_ON_ERROR)['created']);
        self::assertCount(1, glob($directory . '/*.tar') ?: []);
    }

    public function testScheduledBackupFailureIsVisibleAndDoesNotLeaveAnArchive(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        unlink($this->root . '/storage/uploads/document.txt');
        $result = $this->runCli(['backup:scheduled', '--directory=' . $directory]);
        self::assertSame(1, $result['exit']);
        self::assertSame([], glob($directory . '/*.tar') ?: []);
        $status = json_decode((string) file_get_contents($this->root . '/storage/runtime/backup-status.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('failed', $status['status']);
        self::assertNull($status['last_success']);
    }

    public function testMissingBackupDestinationIsReportedEvenAfterRecentSuccess(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        self::assertSame(0, $this->runCli(['backup:scheduled', '--directory=' . $directory])['exit']);
        $statusPath = $this->root . '/storage/runtime/backup-status.json';
        $success = json_decode((string) file_get_contents($statusPath), true, flags: JSON_THROW_ON_ERROR)['last_success'];
        $result = $this->runCli(['backup:scheduled', '--directory=' . $this->directory . '/missing']);
        self::assertSame(1, $result['exit']);
        $status = json_decode((string) file_get_contents($statusPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('failed', $status['status']);
        self::assertSame($success, $status['last_success']);
        self::assertCount(1, glob($directory . '/formflow-*.tar') ?: []);
    }

    public function testConcurrentSchedulersPublishOnlyOneVerifiedArchive(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        $processes = [];
        try {
            for ($i = 0; $i < 4; $i++) {
                $environment = getenv();
                unset($environment['DATABASE_PATH']);
                $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/formflow', 'backup:scheduled', '--directory=' . $directory, '--root=' . $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }
            $created = 0;
            foreach ($processes as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $error);
                self::assertJson($output, $output . $error);
                $created += (int) json_decode($output, true, flags: JSON_THROW_ON_ERROR)['created'];
            }
            $processes = [];
            self::assertSame(1, $created);
            self::assertCount(1, glob($directory . '/formflow-*.tar') ?: []);
            self::assertSame([], glob($directory . '/.formflow-incomplete-*.tar') ?: []);
        } finally {
            foreach ($processes as [$process, $pipes]) {
                if (!is_resource($process)) { continue; }
                proc_terminate($process, 9);
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
    }

    public function testKilledBackupReleasesLockAndAbandonedArchiveIsRemovedOnRestart(): void
    {
        $directory = $this->directory . '/backups';
        mkdir($directory, 0700);
        // A large sparse file keeps real archive creation in progress long
        // enough to terminate the process after the pending file appears.
        $padding = $this->root . '/storage/uploads/padding.bin';
        $file = fopen($padding, 'wb');
        self::assertIsResource($file);
        self::assertTrue(ftruncate($file, 64 * 1024 * 1024));
        fclose($file);
        $environment = getenv();
        unset($environment['DATABASE_PATH']);
        $environment['TMPDIR'] = $this->directory . '/temporary';
        mkdir($environment['TMPDIR'], 0700);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/formflow', 'backup:scheduled', '--directory=' . $directory, '--root=' . $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process);
        try {
            $deadline = microtime(true) + 10;
            do {
                clearstatcache();
                $pending = glob($directory . '/.formflow-incomplete-*.tar') ?: [];
                if ($pending !== []) { break; }
                usleep(1000);
            } while (microtime(true) < $deadline && proc_get_status($process)['running']);
            self::assertNotEmpty($pending, 'Backup ended before its pending archive could be interrupted.');
            proc_terminate($process, 9);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        unlink($padding);
        self::assertSame([], glob($directory . '/formflow-*.tar') ?: []);
        $result = $this->runCli(['backup:scheduled', '--directory=' . $directory]);
        self::assertSame(0, $result['exit'], $result['error']);
        self::assertTrue(json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR)['created']);
        self::assertSame([], glob($directory . '/.formflow-incomplete-*.tar') ?: []);
        self::assertCount(1, glob($directory . '/formflow-*.tar') ?: []);
        self::assertSame([], glob($this->root . '/storage/runtime/scheduled-backup-work/*') ?: []);
    }

    public function testBackupUsesCommittedSnapshotWhileAnotherWriterIsActive(): void
    {
        $writer = new PDO('sqlite:' . $this->database);
        $writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $writer->exec('BEGIN IMMEDIATE');
        try {
            $writer->exec("INSERT INTO submissions (form_id, payload, status, created_at) VALUES ('late', '{}', 'received', '2026-01-01T00:00:00+00:00')");
            $archive = $this->directory . '/concurrent.tar';
            $created = $this->runCli(['backup:create', '--output=' . $archive]);
            self::assertSame(0, $created['exit'], $created['error']);
            $writer->exec('COMMIT');
            $target = $this->directory . '/concurrent-restore';
            $restored = $this->runCli(['backup:restore', '--input=' . $archive, '--target=' . $target]);
            self::assertSame(0, $restored['exit'], $restored['error']);
            $snapshot = new PDO('sqlite:' . $target . '/storage/submissions.sqlite');
            self::assertSame(1, (int) $snapshot->query('SELECT COUNT(*) FROM submissions')->fetchColumn());
            self::assertSame(2, (int) $writer->query('SELECT COUNT(*) FROM submissions')->fetchColumn());
            self::assertSame('attachment content', file_get_contents($target . '/storage/uploads/document.txt'));
        } finally {
            if ($writer->inTransaction()) { $writer->exec('ROLLBACK'); }
        }
    }

    public function testBackupWaitsForActiveOperationBeforeReadingDataAndConfiguration(): void
    {
        $archive = $this->directory . '/coordinated.tar';
        $lock = OperationLock::acquire($this->root, false);
        $environment = getenv();
        unset($environment['DATABASE_PATH']);
        $script = <<<'PHP'
$script = $argv[1];
$_SERVER['argv'] = array_slice($argv, 1);
echo "ready\n";
fflush(STDOUT);
require $script;
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__) . '/bin/formflow', 'backup:create', '--output=' . $archive, '--root=' . $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 10);
            self::assertSame("ready\n", fgets($pipes[1]));
            usleep(200000);
            self::assertTrue(proc_get_status($process)['running']);
            self::assertFileDoesNotExist($archive);

            // These represent one in-flight request changing all three resources.
            file_put_contents($this->root . '/config/forms.php', '<?php return ["revision" => 2];');
            file_put_contents($this->root . '/storage/uploads/document.txt', 'updated attachment');
            $this->submissions->create('contact', ['message' => 'after update'], null);
            $lock->release();

            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error . $output);
            $process = null;
            $target = $this->directory . '/coordinated-restore';
            $result = $this->runCli(['backup:restore', '--input=' . $archive, '--target=' . $target]);
            self::assertSame(0, $result['exit'], $result['error']);
            self::assertSame(['revision' => 2], require $target . '/config/forms.php');
            self::assertSame('updated attachment', file_get_contents($target . '/storage/uploads/document.txt'));
            self::assertSame(2, (int) (new PDO('sqlite:' . $target . '/storage/submissions.sqlite'))->query('SELECT COUNT(*) FROM submissions')->fetchColumn());
        } finally {
            $lock->release();
            if (is_resource($process)) {
                proc_terminate($process, 9);
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
    }

    public function testConcurrentSubmissionAndUploadDeletionCannotProduceACompleteButBrokenArchive(): void
    {
        $script = <<<'PHP'
require $argv[1];
$uploads = $argv[3];
$repository = new \formflow\SqliteSubmissionRepository($argv[2], $uploads);
echo "ready\n";
fflush(STDOUT);
for ($i = 0; $i < 1000; $i++) {
    $name = 'race-' . $i . '.txt';
    file_put_contents($uploads . '/' . $name, 'content-' . $i);
    $id = $repository->create('contact', ['attachment' => ['type' => 'upload', 'stored_name' => $name]], null);
    usleep(3000);
    $repository->delete($id);
}
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__) . '/vendor/autoload.php', $this->database, $this->root . '/storage/uploads'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 10);
            self::assertSame("ready\n", fgets($pipes[1]));
            for ($i = 0; $i < 6; $i++) {
                $archive = $this->directory . '/race-' . $i . '.tar';
                $result = $this->runCli(['backup:create', '--output=' . $archive]);
                if ($result['exit'] !== 0) {
                    self::assertFileDoesNotExist($archive, 'Failed backups must not appear usable.');
                    continue;
                }
                $target = $this->directory . '/race-restore-' . $i;
                $restored = $this->runCli(['backup:restore', '--input=' . $archive, '--target=' . $target]);
                self::assertSame(0, $restored['exit'], $restored['error']);
                $database = new PDO('sqlite:' . $target . '/storage/submissions.sqlite');
                foreach ($database->query('SELECT payload FROM submissions')->fetchAll(PDO::FETCH_COLUMN) as $json) {
                    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                    if (isset($payload['attachment']['stored_name'])) {
                        self::assertFileExists($target . '/storage/uploads/' . $payload['attachment']['stored_name']);
                    }
                }
            }
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    public function testCliRejectsOverwriteAndNonemptyRestore(): void
    {
        $archive = $this->directory . '/backup.tar';
        self::assertSame(0, $this->runCli(['backup:create', '--output=' . $archive])['exit']);
        $hash = hash_file('sha256', $archive);
        $duplicate = $this->runCli(['backup:create', '--output=' . $archive]);
        self::assertSame(1, $duplicate['exit']);
        self::assertStringContainsString('already exists', $duplicate['error']);
        self::assertSame($hash, hash_file('sha256', $archive));
        $rejected = $this->runCli(['backup:restore', '--input=' . $archive, '--target=' . $this->root]);
        self::assertSame(1, $rejected['exit']);
        self::assertStringContainsString('empty', $rejected['error']);
        self::assertNotNull($this->submissions->find($this->submissionId));
    }

    public function testCliRequiresArchiveArguments(): void
    {
        foreach ([['backup:create'], ['backup:restore'], ['backup:restore', '--input=missing.tar']] as $arguments) {
            $result = $this->runCli($arguments);
            self::assertSame(2, $result['exit']);
            self::assertStringContainsString('required', $result['error']);
            self::assertSame('', $result['output']);
        }
    }

    public function testLegacyAdminSnapshotIncludesCommittedWalData(): void
    {
        $content = (new AdminBackupService($this->root))->snapshotDatabase($this->database);
        $target = $this->directory . '/admin-backup.sqlite';
        file_put_contents($target, $content);
        $pdo = new PDO('sqlite:' . $target);
        self::assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame(1, $pdo->query('SELECT count(*) FROM submissions')->fetchColumn());
        self::assertSame('contact', $pdo->query('SELECT form_id FROM forms')->fetchColumn());
    }
}
