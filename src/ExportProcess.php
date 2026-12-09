<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

final class ExportProcess
{
    /** @param list<string> $command
     * @param array<string, string> $environment
     * @param list<int> $allowedCodes */
    public static function run(array $command, string $root, array $environment, array $allowedCodes = [0]): int
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start delivery process.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + 60;
        try {
            do {
                // Remote output can contain credentials and must never reach logs or the UI.
                fread($pipes[1], 8192);
                fread($pipes[2], 8192);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $code = $status['exitcode'];
                    break;
                }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('Delivery process timed out.');
                }
                usleep(10000);
            } while (true);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        if (!in_array($code, $allowedCodes, true)) {
            throw new RuntimeException('Delivery process failed. Check access, authentication and connectivity.');
        }
        return $code;
    }
}
