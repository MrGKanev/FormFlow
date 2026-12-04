<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

/** Coordinates application operations with consistent backups across processes. */
final class OperationLock
{
    /** @param resource $handle */
    private function __construct(private $handle)
    {
    }

    public static function acquire(string $root, bool $exclusive, float $timeoutSeconds = 30): self
    {
        $directory = $root . '/storage/runtime';
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create operation lock directory.');
        }
        $path = $directory . '/operations.lock';
        if (is_link($path)) {
            throw new RuntimeException('Invalid operation lock path.');
        }
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open operation lock.');
        }
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        do {
            if (flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
                return new self($handle);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(50000);
        } while (true);
        fclose($handle);
        throw new RuntimeException('Application is busy with another operation.');
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
