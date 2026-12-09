<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportConfig;
use formflow\FormExportService;
use formflow\GitExportSync;
use formflow\SqliteSubmissionRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class FormExportServiceTest extends TestCase
{
    private string $root;
    private SqliteSubmissionRepository $submissions;
    private FormExportService $service;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-export-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $this->root = (string) realpath($directory);
        $this->submissions = new SqliteSubmissionRepository($this->root . '/submissions.sqlite');
        $this->service = new FormExportService($this->root, $this->submissions);
    }

    protected function tearDown(): void
    {
        putenv('FORMFLOW_GIT_SSH_COMMAND');
        putenv('FORMFLOW_TEST_REMOTE');
        putenv('FORMFLOW_TEST_MIRROR');
        putenv('FORMFLOW_GIT_TOKEN_TEST');
        putenv('FORMFLOW_EXPORT_TEST_ACCESS');
        putenv('FORMFLOW_EXPORT_TEST_SECRET');
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function config(array $overrides = []): array
    {
        return ExportConfig::normalize($overrides + ['enabled' => true, 'fields' => ['name', 'website', 'document', 'missing'], 'filename' => 'catalog/entries.json']);
    }

    private function approve(string $name = 'Example'): int
    {
        $id = $this->submissions->create('directory', [
            'name' => $name, 'website' => 'https://example.com', 'email' => 'private@example.com',
            'document' => ['type' => 'upload', 'relative_path' => '/secret/file'],
        ], 'private-ip-hash');
        $this->submissions->setApproval($id, 'approved');
        return $id;
    }

    public function testAllowlistApprovalAndDeterminism(): void
    {
        $this->approve('Unicode България');
        $pending = $this->submissions->create('directory', ['name' => 'pending'], null);
        $this->submissions->markReviewed($pending);
        $rejected = $this->approve('rejected');
        $this->submissions->setApproval($rejected, 'rejected');
        $blocked = $this->submissions->create('directory', ['name' => 'blocked'], null, 'blocked_spam');
        $this->submissions->setApproval($blocked, 'approved');
        $other = $this->submissions->create('other', ['name' => 'other form'], null);
        $this->submissions->setApproval($other, 'approved');
        $state = $this->service->run('directory', $this->config());
        self::assertSame('exported', $state['result']);
        $output = $this->root . '/' . $state['output'];
        $content = file_get_contents($output);
        $json = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $json['total_records']);
        self::assertSame([['name' => 'Unicode България', 'website' => 'https://example.com', 'document' => null, 'missing' => null]], $json['entries']);
        self::assertStringNotContainsString('private', $content);
        self::assertStringNotContainsString('/secret', $content);
        $again = $this->service->run('directory', $this->config());
        self::assertSame('unchanged', $again['result']);
        self::assertSame($state['checksum'], $again['checksum']);
        self::assertSame($content, file_get_contents($output));
        self::assertSame('not_due', $this->service->run('directory', $this->config(), scheduled: true)['result']);
    }

    public function testUpdatesRejectionsAndDeletionsReachFullSnapshot(): void
    {
        $id = $this->approve();
        $config = $this->config(['fields' => ['name']]);
        $state = $this->service->run('directory', $config);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE submissions SET payload = '{\"name\":\"updated\"}' WHERE id = $id");
        $this->service->run('directory', $config);
        self::assertStringContainsString('updated', file_get_contents($this->root . '/' . $state['output']));
        $this->submissions->setApproval($id, 'rejected');
        self::assertSame(0, $this->service->run('directory', $config)['record_count']);
        $this->submissions->setApproval($id, 'approved');
        self::assertSame(1, $this->service->run('directory', $config)['record_count']);
        $this->submissions->delete($id);
        self::assertSame(0, $this->service->run('directory', $config)['record_count']);
    }

    public function testInvalidPayloadPreservesLastExportAndSchedulesRetry(): void
    {
        $id = $this->approve();
        $config = $this->config();
        $state = $this->service->run('directory', $config);
        $path = $this->root . '/' . $state['output'];
        $before = file_get_contents($path);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE submissions SET payload = 'invalid-json-secret' WHERE id = $id");
        $failed = $this->service->run('directory', $config);
        self::assertSame('failed', $failed['result']);
        self::assertSame(1, $failed['failures']);
        self::assertGreaterThan(time(), $failed['next_run']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($state['last_export'], $failed['last_export']);
        self::assertStringNotContainsString('invalid-json-secret', json_encode($failed));
    }

    public function testSymlinkCannotOverwritePrivateFile(): void
    {
        $config = $this->config(['filename' => 'entries.json']);
        $this->approve();
        $state = $this->service->run('directory', $config);
        $path = $this->root . '/' . $state['output'];
        unlink($path);
        file_put_contents($this->root . '/secret', 'keep');
        symlink($this->root . '/secret', $path);
        self::assertSame('failed', $this->service->run('directory', $config)['result']);
        self::assertSame('keep', file_get_contents($this->root . '/secret'));
    }

    public function testDisabledAndOverlappingJobsDoNotRun(): void
    {
        self::assertSame('disabled', $this->service->run('directory', [])['result']);
        $this->service->status('directory');
        $path = $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/job.lock';
        $lock = fopen($path, 'c');
        flock($lock, LOCK_EX);
        try {
            self::assertSame('busy', $this->service->run('directory', $this->config())['result']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testPreviewIsBoundedAndUsesSamePrivacyRules(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->approve();
        }
        $preview = $this->service->preview('directory', $this->config());
        self::assertCount(20, json_decode($preview, true)['entries']);
        self::assertStringNotContainsString('private@example.com', $preview);
        self::assertStringNotContainsString('relative_path', $preview);
    }

    private function due(string $formId = 'directory'): void
    {
        $path = $this->root . '/storage/runtime/exports/' . hash('sha256', $formId) . '/state.json';
        $state = json_decode(file_get_contents($path), true);
        $state['next_run'] = 0;
        $state['rate_ready'] = 0;
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function testMappingFiltersSortingApprovalAndNullHandling(): void
    {
        foreach ([['name' => 'B', 'score' => '20', 'empty' => '', 'missing' => null], ['name' => 'A', 'score' => '10'], ['name' => 'C', 'score' => '5']] as $payload) {
            $this->submissions->create('directory', $payload, null);
        }
        $config = $this->config([
            'fields' => ['name', 'score', 'empty', 'missing'], 'approval' => 'all',
            'mapping' => ['name' => 'title'], 'filters' => [['field' => 'score', 'operator' => 'gte', 'value' => '10']],
            'sort_by' => 'name', 'sort_direction' => 'asc', 'null_values' => 'omit', 'empty_values' => 'omit',
        ]);
        $state = $this->service->run('directory', $config);
        $data = json_decode(file_get_contents($this->root . '/' . $state['output']), true);
        self::assertSame([['title' => 'A', 'score' => '10'], ['title' => 'B', 'score' => '20']], $data['entries']);
        self::assertSame(2, $state['record_count']);
        $config['date_from'] = '2000-01-01';
        $config['date_to'] = '2000-01-02';
        self::assertSame(0, $this->service->run('directory', $config)['record_count']);
    }

    public function testSelectedEventsAreCoalescedAndRateLimitedIncludingRawUpdatesAndDeletion(): void
    {
        $first = $this->approve();
        $config = $this->config(['triggers' => ['create', 'approval', 'update', 'delete'], 'debounce_seconds' => 0]);
        self::assertSame('exported', $this->service->run('directory', $config, scheduled: true)['result']);
        $second = $this->submissions->create('directory', ['name' => 'second'], null);
        self::assertSame('not_due', $this->service->run('directory', $config, scheduled: true)['result']);
        $this->due();
        self::assertSame('unchanged', $this->service->run('directory', $config, scheduled: true)['result']);
        $this->submissions->setApproval($second, 'approved');
        $this->due();
        self::assertSame(2, $this->service->run('directory', $config, scheduled: true)['record_count']);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE submissions SET payload = '{\"name\":\"changed\"}' WHERE id = $first");
        $this->due();
        $changed = $this->service->run('directory', $config, scheduled: true);
        self::assertSame('exported', $changed['result']);
        self::assertStringContainsString('changed', file_get_contents($this->root . '/' . $changed['output']));
        $this->submissions->markReviewed($first);
        $this->due();
        self::assertSame('not_due', $this->service->run('directory', $config, scheduled: true)['result']);
        $this->submissions->delete($second);
        $this->due();
        self::assertSame(1, $this->service->run('directory', $config, scheduled: true)['record_count']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM form_export_changes')->fetchColumn());
    }

    public function testDebouncingAndManualOnlyMode(): void
    {
        $this->approve();
        $config = $this->config(['triggers' => ['create'], 'debounce_seconds' => 3600]);
        $this->service->run('directory', $config, scheduled: true);
        $this->approve('another');
        $this->due();
        self::assertSame('debouncing', $this->service->run('directory', $config, scheduled: true)['result']);
        $config['triggers'] = [];
        self::assertSame('not_due', $this->service->run('directory', $config, scheduled: true)['result']);
        self::assertSame(2, $this->service->run('directory', $config)['record_count']);
    }

    public function testAdditionalFormatsUseTheSameMappedSnapshot(): void
    {
        $this->approve('A & <B>');
        $config = $this->config(['fields' => ['name'], 'mapping' => ['name' => 'title'], 'destinations' => [
            ['format' => 'csv', 'filename' => 'entries.csv'], ['format' => 'xml', 'filename' => 'entries.xml'], ['format' => 'jsonl', 'filename' => 'entries.jsonl'],
        ]]);
        $state = $this->service->run('directory', $config);
        self::assertCount(4, $state['files']);
        foreach ($state['files'] as $file) {
            self::assertSame(1, $file['record_count']);
            self::assertFileExists($this->root . '/' . $file['output']);
        }
        $base = $this->root . '/storage/exports/' . hash('sha256', 'directory');
        self::assertStringContainsString('title', file_get_contents($base . '/entries.csv'));
        self::assertStringContainsString('A &amp; &lt;B&gt;', file_get_contents($base . '/entries.xml'));
        $lines = file($base . '/entries.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertSame(['title' => 'A & <B>'], json_decode($lines[0], true));
        self::assertSame(1, json_decode($lines[1], true)['_metadata']['total_records']);
        self::assertSame('unchanged', $this->service->run('directory', $config)['result']);
    }

    public function testIncrementalWritesDeltaAndFullRecoverySnapshot(): void
    {
        $first = $this->approve('One');
        $config = $this->config(['fields' => ['name'], 'mode' => 'incremental', 'filename' => 'entries.jsonl', 'format' => 'jsonl', 'metadata' => false]);
        $base = $this->root . '/storage/exports/' . hash('sha256', 'directory');
        $rows = static fn (string $file): array => array_map(static fn (string $l): array => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES));

        self::assertSame('exported', $this->service->run('directory', $config)['result']);
        self::assertSame(['reset', 'upsert'], array_column($rows($base . '/entries.jsonl'), '_operation'));
        $cursor = $rows($base . '/entries.jsonl')[0]['_cursor'];
        self::assertSame('unchanged', $this->service->run('directory', $config)['result']);

        $second = $this->approve('Two');
        $this->submissions->delete($first);
        self::assertSame('exported', $this->service->run('directory', $config)['result']);
        $delta = $rows($base . '/entries.jsonl');
        self::assertSame([['delete', $first], ['upsert', $second]], array_map(static fn (array $r): array => [$r['_operation'], $r['_id']], $delta));
        self::assertSame($cursor, $delta[0]['_base_cursor']);
        $snapshot = $rows($base . '/entries.snapshot.jsonl');
        self::assertSame(['reset', 'upsert'], array_column($snapshot, '_operation'));
        self::assertSame('Two', $snapshot[1]['name']);
    }

    public function testIncrementalPreviewDoesNotCreateOrModifyCheckpointState(): void
    {
        $this->approve();
        $config = $this->config(['mode' => 'incremental']);
        $runtime = $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory');
        $rows = json_decode($this->service->preview('directory', $config), true)['entries'];
        self::assertSame(['reset', 'upsert'], array_column($rows, '_operation'));
        self::assertNotEmpty($rows[0]['_cursor']);
        self::assertSame($rows[0]['_cursor'], $rows[1]['_cursor']);
        self::assertDirectoryDoesNotExist($runtime);
        $this->service->run('directory', $config);
        $before = [file_get_contents($runtime . '/state.json'), hash_file('sha256', $runtime . '/incremental.sqlite')];
        $this->approve('Another');
        $this->service->preview('directory', $config);
        self::assertSame($before, [file_get_contents($runtime . '/state.json'), hash_file('sha256', $runtime . '/incremental.sqlite')]);
    }

    public function testIncrementalCsvAndXmlShareDeltaAndSnapshotBatch(): void
    {
        $this->approve('Old');
        $config = $this->config(['fields' => ['name'], 'mode' => 'incremental', 'destinations' => [
            ['format' => 'csv', 'filename' => 'entries.csv'], ['format' => 'xml', 'filename' => 'entries.xml'],
        ]]);
        $first = $this->service->run('directory', $config);
        $id = $this->approve('New');
        $state = $this->service->run('directory', $config);
        self::assertSame('exported', $state['result']);
        self::assertCount(6, $state['files']);
        $base = $this->root . '/storage/exports/' . hash('sha256', 'directory');
        foreach ($state['files'] as $name => $file) {
            $snapshot = str_contains($name, '.snapshot.');
            self::assertSame($snapshot ? 3 : 1, $file['record_count']);
            $content = file_get_contents($this->root . '/' . $file['output']);
            self::assertStringContainsString($state['cursor'], $content);
            self::assertSame(!$snapshot, str_contains($content, $first['cursor']));
            self::assertStringContainsString('New', $content);
            self::assertSame($snapshot, str_contains($content, 'Old'));
        }
        $csv = fopen($base . '/entries.csv', 'rb');
        try {
            $columns = fgetcsv($csv, escape: '');
            $row = array_combine($columns, fgetcsv($csv, escape: ''));
            self::assertSame(['_operation' => 'upsert', '_id' => (string) $id, '_cursor' => $state['cursor'], '_base_cursor' => $first['cursor'], 'name' => 'New'], $row);
            self::assertFalse(fgetcsv($csv, escape: ''));
        } finally {
            fclose($csv);
        }
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($base . '/entries.xml'));
        self::assertSame(1, $xml->getElementsByTagName('entry')->length);
        self::assertSame('upsert', $xml->getElementsByTagName('field')->item(0)->textContent);
        self::assertSame((string) $id, $xml->getElementsByTagName('field')->item(1)->textContent);
        self::assertTrue($xml->load($base . '/entries.snapshot.xml'));
        self::assertSame(3, $xml->getElementsByTagName('entry')->length);
    }

    public function testIncrementalWithoutTargetsAcknowledgesImmediately(): void
    {
        $this->approve('Old');
        $config = $this->config(['fields' => ['name'], 'mode' => 'incremental']);
        $first = $this->service->run('directory', $config);
        self::assertFalse($first['sync_pending']);
        $id = $this->approve('New');
        $second = $this->service->run('directory', $config);
        $rows = json_decode(file_get_contents($this->root . '/' . $second['output']), true)['entries'];
        self::assertSame([['_operation' => 'upsert', '_id' => $id, '_cursor' => $second['cursor'], '_base_cursor' => $first['cursor'], 'name' => 'New']], $rows);
        $pdo = new PDO('sqlite:' . $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/incremental.sqlite');
        self::assertFalse(json_decode($pdo->query('SELECT data FROM checkpoint')->fetchColumn(), true)['pending']);
    }

    public function testMidWriteFailurePreservesFilesAndDoesNotAcknowledgeCursor(): void
    {
        $this->approve('Old');
        $config = $this->config(['fields' => ['name'], 'mode' => 'incremental', 'destinations' => [['format' => 'csv', 'filename' => 'secondary/entries.csv']]]);
        $first = $this->service->run('directory', $config);
        $before = [];
        foreach ($first['files'] as $file) {
            $before[$file['output']] = file_get_contents($this->root . '/' . $file['output']);
        }
        $this->approve('New');
        $directory = $this->root . '/storage/exports/' . hash('sha256', 'directory') . '/secondary';
        chmod($directory, 0500);
        if (is_writable($directory)) {
            chmod($directory, 0700);
            self::markTestSkipped('Requires a user that cannot write to read-only directories.');
        }
        set_error_handler(static function (int $severity, string $message): never {
            throw new \RuntimeException($message);
        });
        try {
            $failed = $this->service->run('directory', $config);
        } finally {
            restore_error_handler();
            chmod($directory, 0700);
        }
        self::assertSame('failed', $failed['result']);
        self::assertSame([], glob(dirname($directory) . '/catalog/.export-*'));
        self::assertSame([], glob($directory . '/.export-*'));
        foreach ($before as $output => $content) {
            self::assertSame($content, file_get_contents($this->root . '/' . $output), $output);
        }
        $pdo = new PDO('sqlite:' . $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/incremental.sqlite');
        $checkpoint = json_decode($pdo->query('SELECT data FROM checkpoint')->fetchColumn(), true);
        self::assertTrue($checkpoint['pending']);
        self::assertSame($first['cursor'], $checkpoint['base_cursor']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM baseline')->fetchColumn());
        self::assertSame('exported', $this->service->run('directory', $config)['result']);
    }

    public function testScheduledExportRunsAfterDebounceWindow(): void
    {
        $this->approve();
        $config = $this->config(['triggers' => ['approval'], 'debounce_seconds' => 60]);
        self::assertSame('exported', $this->service->run('directory', $config, scheduled: true)['result']);
        $this->approve('New');
        $this->due();
        self::assertSame('debouncing', $this->service->run('directory', $config, scheduled: true)['result']);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE form_export_changes SET changed_at = unixepoch() - 61 WHERE form_id = 'directory'");
        $this->due();
        $state = $this->service->run('directory', $config, scheduled: true);
        self::assertSame('exported', $state['result']);
        self::assertSame(2, $state['record_count']);
    }

    public function testRetryBackoffDoublesAndSuccessClearsFailures(): void
    {
        $fail = true;
        [$service, $config] = $this->s3Service($fail);
        $this->approve();
        foreach ([120, 240, 480] as $index => $delay) {
            if ($index > 0) {
                $this->due();
            }
            $before = time();
            $state = $service->run('directory', $config(), true, true);
            self::assertSame('failed', $state['result']);
            self::assertSame($index + 1, $state['failures']);
            self::assertGreaterThanOrEqual($before + $delay, $state['next_run']);
            self::assertLessThanOrEqual(time() + $delay, $state['next_run']);
            self::assertSame('not_due', $service->run('directory', $config(), true, true)['result']);
        }
        $fail = false;
        $this->due();
        $state = $service->run('directory', $config(), true, true);
        self::assertSame('pushed', $state['result']);
        self::assertSame(0, $state['failures']);
        self::assertNull($state['error']);
    }

    public function testHistoryRetainsLastHundredEntriesWithMetrics(): void
    {
        $this->approve();
        $config = $this->config();
        $state = $this->service->run('directory', $config);
        $state['history'] = array_map(static fn (int $i): array => ['sentinel' => $i], range(1, 100));
        $path = $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/state.json';
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
        $state = $this->service->run('directory', $config);
        self::assertCount(100, $state['history']);
        self::assertSame(['sentinel' => 2], $state['history'][0]);
        $last = $state['history'][99];
        self::assertSame('unchanged', $last['result']);
        self::assertSame(1, $last['record_count']);
        self::assertSame(array_sum(array_column($state['files'], 'file_size')), $last['file_size']);
        self::assertGreaterThan(0, $last['file_size']);
        self::assertSame($state['duration_ms'], $last['duration_ms']);
        self::assertGreaterThanOrEqual(0, $last['duration_ms']);
    }

    /** @return array{0: FormExportService, 1: \Closure} */
    private function s3Service(bool &$fail): array
    {
        putenv('FORMFLOW_EXPORT_TEST_ACCESS=a');
        putenv('FORMFLOW_EXPORT_TEST_SECRET=b');
        $http = static function () use (&$fail): array {
            return ['statusCode' => $fail ? 500 : 200, 'body' => '', 'error' => ''];
        };
        $service = new FormExportService($this->root, $this->submissions, new \formflow\ExportDelivery($this->root, $http));
        return [$service, fn (): array => $this->config([
            'fields' => ['name'], 'mode' => 'incremental', 'filename' => 'entries.jsonl', 'format' => 'jsonl', 'metadata' => false,
            'deliveries' => [['enabled' => '1', 'type' => 's3', 'endpoint' => 'https://storage.example.com', 'bucket' => 'public-data', 'region' => 'us-east-1', 'access_key_env' => 'FORMFLOW_EXPORT_TEST_ACCESS', 'secret_key_env' => 'FORMFLOW_EXPORT_TEST_SECRET']],
        ])];
    }

    public function testIncrementalCursorIsAcknowledgedOnlyAfterSuccessfulSync(): void
    {
        $fail = true;
        [$service, $config] = $this->s3Service($fail);
        $first = $this->approve('One');
        $file = $this->root . '/storage/exports/' . hash('sha256', 'directory') . '/entries.jsonl';
        $cursor = static fn (): string => json_decode((string) strtok((string) file_get_contents($file), "\n"), true)['_cursor'];

        self::assertSame('failed', $service->run('directory', $config(), true)['result']);
        $pending = $cursor();
        // A failed delivery is retried with the same batch and then acknowledged.
        $fail = false;
        self::assertSame('pushed', $service->run('directory', $config(), true)['result']);
        self::assertSame($pending, $cursor());

        // Next change is a delta based on the acknowledged cursor.
        $second = $this->approve('Two');
        $fail = true;
        self::assertSame('failed', $service->run('directory', $config(), true)['result']);
        // The data changes again before the retry: the superseded delivery is reset for every consumer.
        $this->submissions->delete($first);
        $fail = false;
        self::assertSame('pushed', $service->run('directory', $config(), true)['result']);
        $rows = array_map(static fn (string $l): array => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES));
        self::assertSame(['reset', 'upsert'], array_column($rows, '_operation'));
        self::assertSame($second, $rows[1]['_id']);
    }

    public function testSwitchingBetweenFullAndIncrementalModes(): void
    {
        $this->approve('One');
        $base = $this->root . '/storage/exports/' . hash('sha256', 'directory');
        $full = $this->config(['fields' => ['name'], 'filename' => 'entries.jsonl', 'format' => 'jsonl', 'metadata' => false]);
        $incremental = $this->config(['fields' => ['name'], 'filename' => 'entries.jsonl', 'format' => 'jsonl', 'metadata' => false, 'mode' => 'incremental']);

        $this->service->run('directory', $full);
        self::assertSame(['name' => 'One'], json_decode((string) file($base . '/entries.jsonl')[0], true));
        self::assertFileDoesNotExist($base . '/entries.snapshot.jsonl');

        $state = $this->service->run('directory', $incremental);
        self::assertSame('exported', $state['result']);
        self::assertSame('reset', json_decode((string) file($base . '/entries.jsonl')[0], true)['_operation']);
        self::assertArrayHasKey('cursor', $state);

        $state = $this->service->run('directory', $full);
        self::assertSame(['name' => 'One'], json_decode((string) file($base . '/entries.jsonl')[0], true));
        self::assertArrayNotHasKey('cursor', $state);
    }

    public function testVolatileTimestampDoesNotRewriteOrCommitUnchangedData(): void
    {
        $this->approve();
        $config = $this->config(['timestamp' => true]);
        $state = $this->service->run('directory', $config);
        $path = $this->root . '/' . $state['output'];
        $data = json_decode(file_get_contents($path), true);
        $data['exported_at'] = '2000-01-01T00:00:00+00:00';
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
        $statePath = $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/state.json';
        $state['files'][$config['filename']]['checksum'] = hash_file('sha256', $path);
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        self::assertSame('unchanged', $this->service->run('directory', $config)['result']);
        self::assertSame('2000-01-01T00:00:00+00:00', json_decode(file_get_contents($path), true)['exported_at']);
        $this->approve('new entry');
        self::assertSame('exported', $this->service->run('directory', $config)['result']);
        self::assertNotSame('2000-01-01T00:00:00+00:00', json_decode(file_get_contents($path), true)['exported_at']);
    }

    public function testCronDoesNotBlockSelectedEventsAndRetainsVersionsWithinLimit(): void
    {
        $first = $this->approve('first');
        $config = $this->config(['triggers' => ['schedule', 'approval'], 'debounce_seconds' => 0, 'cron' => '0 0 * * *', 'version_limit' => 2]);
        $initial = $this->service->run('directory', $config, scheduled: true);
        self::assertSame('exported', $initial['result']);
        self::assertGreaterThan(time(), $initial['next_schedule']);
        $this->due();
        self::assertSame('not_due', $this->service->run('directory', $config, scheduled: true)['result']);
        $this->approve('second');
        $second = $this->service->run('directory', $config, scheduled: true);
        self::assertSame('exported', $second['result']);
        $this->submissions->setApproval($first, 'rejected');
        $this->due();
        $third = $this->service->run('directory', $config, scheduled: true);
        self::assertSame('exported', $third['result']);
        $versions = (new \formflow\ExportVersions($this->root))->all('directory');
        self::assertCount(2, $versions);
        self::assertSame($third['version'], $versions[0]['id']);
        self::assertSame($second['version'], $versions[1]['id']);
        self::assertDirectoryDoesNotExist($this->root . '/storage/export-versions/' . hash('sha256', 'directory') . '/' . $initial['version']);
        self::assertGreaterThan(0, $third['memory_peak_bytes']);
        self::assertGreaterThanOrEqual(0, $third['duration_ms']);
        $this->service->run('directory', $config);
        self::assertCount(2, (new \formflow\ExportVersions($this->root))->all('directory'));
    }

    private function git(array $arguments): string
    {
        $process = proc_open(['git', ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        return trim($output);
    }

    private function remote(): string
    {
        $remote = $this->root . '/remote.git';
        $seed = $this->root . '/seed';
        $this->git(['init', '--bare', $remote]);
        $this->git(['init', '-b', 'main', $seed]);
        file_put_contents($seed . '/index.html', '<h1>Static site</h1>');
        $this->git(['-C', $seed, 'add', 'index.html']);
        $this->git(['-C', $seed, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-m', 'Initial']);
        $this->git(['-C', $seed, 'push', $remote, 'main']);
        $script = $this->root . '/ssh-test';
        file_put_contents($script, <<<'SH'
#!/bin/sh
unset GIT_CONFIG_PARAMETERS GIT_CONFIG_COUNT
case "$*" in *mirror.git*) FORMFLOW_TEST_REMOTE="$FORMFLOW_TEST_MIRROR" ;; esac
case "$*" in
*git-upload-pack*) exec git-upload-pack "$FORMFLOW_TEST_REMOTE" ;;
*git-receive-pack*) exec git-receive-pack "$FORMFLOW_TEST_REMOTE" ;;
*) exit 1 ;;
esac
SH);
        chmod($script, 0700);
        putenv('FORMFLOW_GIT_SSH_COMMAND=' . $script);
        putenv('FORMFLOW_TEST_REMOTE=' . $remote);
        return $remote;
    }

    public function testMultipleOutputsAreCommittedTogetherAndLocalExportKeepsSyncPending(): void
    {
        $remote = $this->remote();
        $this->approve();
        $config = $this->config(['repository' => 'git@example.com:site.git', 'triggers' => ['approval'], 'debounce_seconds' => 0, 'destinations' => [['format' => 'csv', 'filename' => 'entries.csv']]]);
        $local = $this->service->run('directory', $config);
        self::assertTrue($local['sync_pending']);
        $this->due();
        $pushed = $this->service->run('directory', $config, true, true);
        self::assertSame('pushed', $pushed['result']);
        self::assertFalse($pushed['sync_pending']);
        self::assertSame("data/catalog/entries.json\ndata/entries.csv", $this->git(['--git-dir=' . $remote, 'diff-tree', '--no-commit-id', '--name-only', '-r', 'main']));
        self::assertSame('2', $this->git(['--git-dir=' . $remote, 'rev-list', '--count', 'main']));
    }

    public function testAdditionalGitRepositoriesReceiveTheSameSnapshot(): void
    {
        $remote = $this->remote();
        $mirror = $this->root . '/mirror.git';
        $this->git(['clone', '--bare', $remote, $mirror]);
        putenv('FORMFLOW_TEST_MIRROR=' . $mirror);
        $this->approve();
        $config = $this->config(['deliveries' => [
            ['type' => 'git', 'repository' => 'git@example.com:site.git', 'target_directory' => 'one'],
            ['type' => 'git', 'repository' => 'git@example.com:mirror.git', 'target_directory' => 'two'],
        ]]);
        $state = $this->service->run('directory', $config, true);
        self::assertSame('pushed', $state['result']);
        self::assertCount(2, $state['destinations']);
        $one = $this->git(['--git-dir=' . $remote, 'show', 'main:one/catalog/entries.json']);
        $two = $this->git(['--git-dir=' . $mirror, 'show', 'main:two/catalog/entries.json']);
        self::assertSame($one, $two);
        self::assertSame('unchanged', $this->service->run('directory', $config, true)['result']);
    }

    public function testHttpsCredentialsAreProvidedByAskpassWithoutBeingStored(): void
    {
        $this->remote();
        putenv('FORMFLOW_GIT_TOKEN_TEST=example-test-token');
        $config = $this->config(['repository' => 'git@example.com:site.git', 'token_env' => 'FORMFLOW_GIT_TOKEN_TEST', 'username' => 'directory-owner']);
        (new GitExportSync($this->root))->test($config);
        $helper = $this->root . '/storage/runtime/export-auth/askpass';
        self::assertStringNotContainsString('example-test-token', file_get_contents($helper));
        self::assertSame(0700, fileperms($helper) & 0777);
        $environment = array_merge(getenv(), ['FORMFLOW_EXPORT_TOKEN' => 'example-test-token', 'FORMFLOW_EXPORT_USERNAME' => 'directory-owner']);
        foreach (['Username for https://example.com' => 'directory-owner', 'Password for https://example.com' => 'example-test-token'] as $prompt => $expected) {
            $process = proc_open([$helper, $prompt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            self::assertIsResource($process);
            self::assertSame($expected, trim(stream_get_contents($pipes[1])));
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));
        }
        self::assertStringNotContainsString('example-test-token', json_encode($config));
    }

    public function testGitSyncOnlyGeneratedFileSkipsUnchangedAndRetriesRejectedPush(): void
    {
        $remote = $this->remote();
        $config = $this->config(['repository' => 'git@example.com:site.git', 'fields' => ['name']]);
        (new GitExportSync($this->root))->test($config);
        $this->approve();
        self::assertSame('pushed', $this->service->run('directory', $config, true)['result']);
        self::assertSame('data/catalog/entries.json', $this->git(['--git-dir=' . $remote, 'diff-tree', '--no-commit-id', '--name-only', '-r', 'main']));
        $head = $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']);
        self::assertSame('unchanged', $this->service->run('directory', $config, true)['result']);
        self::assertSame($head, $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']));
        $hook = $remote . '/hooks/pre-receive';
        file_put_contents($hook, "#!/bin/sh\necho 'secret-token' >&2\nexit 1\n");
        chmod($hook, 0700);
        $this->approve('new entry');
        $failed = $this->service->run('directory', $config, true);
        self::assertSame('failed', $failed['result']);
        self::assertStringNotContainsString('secret-token', json_encode($failed));
        self::assertSame(2, json_decode(file_get_contents($this->root . '/' . $failed['output']), true)['total_records']);
        self::assertSame($head, $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']));
        unlink($hook);
        self::assertSame('pushed', $this->service->run('directory', $config, true)['result']);
        self::assertSame(2, json_decode($this->git(['--git-dir=' . $remote, 'show', 'main:data/catalog/entries.json']), true)['total_records']);
        self::assertSame("data/catalog/entries.json\nindex.html", $this->git(['--git-dir=' . $remote, 'ls-tree', '-r', '--name-only', 'main']));
    }
}
