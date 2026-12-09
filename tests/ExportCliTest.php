<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\TestCase;

final class ExportCliTest extends TestCase
{
    use MonitoringFixture;

    private function runCommand(array $arguments): array
    {
        $environment = array_merge(getenv(), ['DATABASE_PATH' => 'storage/submissions.sqlite']);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/formflow', ...$arguments, '--root=' . $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output, $error];
    }

    public function testWorkerUsesFormIntervalsAndManualCommandReflectsDeletion(): void
    {
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/forms.php', <<<'PHP_CONFIG'
<?php return [
    'directory' => ['export' => ['enabled' => true, 'fields' => ['name']]],
    'private' => ['recipient' => 'private@example.com'],
];
PHP_CONFIG);
        $repository = new SqliteSubmissionRepository($this->root . '/storage/submissions.sqlite');
        $id = $repository->create('directory', ['name' => 'Ada', 'email' => 'private@example.com'], null);
        $repository->setApproval($id, 'approved');
        [$exit, $output, $error] = $this->runCommand(['exports:work']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('"result":"exported"', $output);
        self::assertStringContainsString('"result":"disabled"', $output);
        [$statusExit, $statusOutput, $statusError] = $this->runCommand(['exports:status', '--form=directory']);
        self::assertSame(0, $statusExit, $statusError);
        $status = json_decode($statusOutput, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $status['state']['record_count']);
        self::assertSame('completed', $status['worker']['status']);
        self::assertSame(1, $status['worker']['summary']['attempted']);
        self::assertSame(1, $status['worker']['summary']['skipped']);
        $path = $this->root . '/storage/exports/' . hash('sha256', 'directory') . '/entries.json';
        self::assertSame(1, json_decode(file_get_contents($path), true)['total_records']);
        [$exit, $output, $error] = $this->runCommand(['exports:work']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('"result":"not_due"', $output);
        $repository->delete($id);
        [$exit, $output, $error] = $this->runCommand(['exports:run', '--form=directory']);
        self::assertSame(0, $exit, $error);
        self::assertSame(0, json_decode(file_get_contents($path), true)['total_records']);
        [$exit, $output, $error] = $this->runCommand(['exports:run', '--form=missing']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('Form not found', $error);
    }

    public function testMissingDatabaseIsNotRecreated(): void
    {
        [$exit, $output, $error] = $this->runCommand(['exports:work']);
        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertStringContainsString('database is unavailable', $error);
        self::assertFileDoesNotExist($this->root . '/storage/submissions.sqlite');
    }
}
