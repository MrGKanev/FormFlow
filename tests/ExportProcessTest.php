<?php

declare(strict_types=1);

namespace formflow\Tests;

use PHPUnit\Framework\TestCase;

final class ExportProcessTest extends TestCase
{
    use MonitoringFixture;

    private function runChild(string $code, array $allowed = [0]): array
    {
        $script = <<<'PHP_SCRIPT'
require $argv[1];
try {
    $code = \formflow\ExportProcess::run([PHP_BINARY, '-r', $argv[2], $argv[3]], $argv[4], getenv(), json_decode($argv[5], true));
    echo json_encode(['code' => $code]);
} catch (\RuntimeException $exception) {
    echo json_encode(['error' => $exception->getMessage()]);
}
PHP_SCRIPT;
        $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__) . '/vendor/autoload.php', $code, $this->root . '/completed', $this->root, json_encode($allowed)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $deadline = microtime(true) + 5;
        try {
            while (proc_get_status($process)['running']) {
                if (microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    self::fail('Export process blocked while draining output.');
                }
                usleep(10000);
            }
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            self::assertSame('', $error);
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testLargeStdoutAndStderrAreDrainedWithoutBlocking(): void
    {
        $result = $this->runChild('for ($i=0; $i<64; $i++) { fwrite(STDOUT,str_repeat("a",4096)); fwrite(STDERR,str_repeat("b",4096)); } file_put_contents($argv[1], "done");');
        self::assertSame(['code' => 0], $result);
        self::assertSame('done', file_get_contents($this->root . '/completed'));
    }

    public function testNonzeroExitIsReportedWithoutLeakingRemoteOutput(): void
    {
        $result = $this->runChild('fwrite(STDOUT,"private-token"); fwrite(STDERR,"private-key"); exit(7);');
        self::assertSame(['error' => 'Delivery process failed. Check access, authentication and connectivity.'], $result);
        self::assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testAllowedDifferenceExitCodeIsReturned(): void
    {
        self::assertSame(['code' => 1], $this->runChild('exit(1);', [0, 1]));
    }
}
