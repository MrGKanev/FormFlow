<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportConfig;
use formflow\ExportDelivery;
use formflow\FormExportService;
use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportRecoveryTest extends TestCase
{
    use MonitoringFixture;

    public static function interruptionStages(): iterable
    {
        yield 'during file writes' => ['write'];
        yield 'during delivery' => ['delivery'];
    }

    #[DataProvider('interruptionStages')]
    public function testKilledExporterReleasesLockAndRecoversUnacknowledgedBatch(string $stage): void
    {
        $this->root = (string) realpath($this->root);
        $previous = getenv('FORMFLOW_EXPORT_RECOVERY_KEY');
        putenv('FORMFLOW_EXPORT_RECOVERY_KEY=recovery-secret');
        $database = $this->root . '/data.sqlite';
        $repository = new SqliteSubmissionRepository($database);
        $id = $repository->create('contact', ['name' => 'Old'], null);
        $repository->setApproval($id, 'approved');
        $config = ExportConfig::normalize(['enabled' => true, 'mode' => 'incremental', 'fields' => ['name'], 'metadata' => false,
            'destinations' => [['format' => 'xml', 'filename' => 'entries.xml']],
            'deliveries' => [['type' => 's3', 'endpoint' => 'https://storage.example.test', 'bucket' => 'public-data', 'access_key_env' => 'FORMFLOW_EXPORT_RECOVERY_KEY', 'secret_key_env' => 'FORMFLOW_EXPORT_RECOVERY_KEY']],
        ]);
        $delivery = new ExportDelivery($this->root, static fn (): array => ['statusCode' => 200, 'body' => '', 'error' => '']);
        $service = new FormExportService($this->root, $repository, $delivery);
        $process = null;
        try {
            $first = $service->run('contact', $config, true);
            self::assertSame('pushed', $first['result']);
            $before = [];
            foreach ($first['files'] as $file) {
                $before[$file['output']] = file_get_contents($this->root . '/' . $file['output']);
            }
            $new = $repository->create('contact', ['name' => 'New'], null);
            $repository->setApproval($new, 'approved');
            $script = <<<'PHP_SCRIPT'
namespace formflow {
function fwrite($handle, string $value): int|false {
    if ($GLOBALS['stage'] === 'write' && str_starts_with($value, '<?xml')) {
        file_put_contents($GLOBALS['root'] . '/ready', 'ready');
        while (true) { usleep(10000); }
    }
    return \fwrite($handle, $value);
}
}
namespace {
require $argv[1];
$root = $argv[2]; $stage = $argv[3];
$http = static function () use ($root, $stage): array {
    if ($stage === 'delivery') {
        file_put_contents($root . '/ready', 'ready');
        while (true) { usleep(10000); }
    }
    return ['statusCode' => 200, 'body' => '', 'error' => ''];
};
$service = new \formflow\FormExportService($root, new \formflow\SqliteSubmissionRepository($root . '/data.sqlite'), new \formflow\ExportDelivery($root, $http));
$service->run('contact', json_decode($argv[4], true), true);
}
PHP_SCRIPT;
            $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__) . '/vendor/autoload.php', $this->root, $stage, json_encode($config)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $deadline = microtime(true) + 5;
            while (!is_file($this->root . '/ready')) {
                if (!proc_get_status($process)['running'] || microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    self::fail('Export did not reach the interruption barrier: ' . stream_get_contents($pipes[2]));
                }
                usleep(10000);
            }
            self::assertSame('busy', $service->run('contact', $config, true)['result']);
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $process = null;
            $checkpoint = new \PDO('sqlite:' . $this->root . '/storage/runtime/exports/' . hash('sha256', 'contact') . '/incremental.sqlite');
            $pending = json_decode($checkpoint->query('SELECT data FROM checkpoint')->fetchColumn(), true);
            self::assertTrue($pending['pending']);
            self::assertSame($first['cursor'], $pending['base_cursor']);
            if ($stage === 'write') {
                foreach ($before as $path => $content) {
                    self::assertSame($content, file_get_contents($this->root . '/' . $path));
                }
            }
            $recovered = $service->run('contact', $config, true);
            self::assertSame('pushed', $recovered['result']);
            self::assertSame($pending['cursor'], $recovered['cursor']);
            self::assertFalse(json_decode($checkpoint->query('SELECT data FROM checkpoint')->fetchColumn(), true)['pending']);
            $entries = json_decode(file_get_contents($this->root . '/' . $recovered['output']), true);
            self::assertSame(['upsert'], array_column($entries, '_operation'));
            self::assertSame($new, $entries[0]['_id']);
            $snapshot = json_decode(file_get_contents($this->root . '/' . $recovered['files']['entries.snapshot.json']['output']), true);
            self::assertSame(['reset', 'upsert', 'upsert'], array_column($snapshot, '_operation'));
            self::assertSame(['Old', 'New'], array_column(array_slice($snapshot, 1), 'name'));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
            putenv($previous === false ? 'FORMFLOW_EXPORT_RECOVERY_KEY' : 'FORMFLOW_EXPORT_RECOVERY_KEY=' . $previous);
        }
    }
}
