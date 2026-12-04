<?php

declare(strict_types=1);

namespace formflow;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** Creates and verifies an archive in an isolated restore directory. */
final class ScheduledBackup
{
    public function __construct(private readonly string $root, private readonly string $directory)
    {
    }

    /** @return array{created: bool, archive: ?string} */
    public function run(string $databasePath, int $intervalSeconds = 86400): array
    {
        $runtime = $this->root . '/storage/runtime';
        if (!is_dir($runtime) && !mkdir($runtime, 0770, true) && !is_dir($runtime)) {
            throw new RuntimeException('Cannot create backup status directory.');
        }
        $lock = fopen($runtime . '/scheduled-backup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock scheduled backup.');
        }
        $heartbeat = new WorkerHeartbeat($this->root);
        $archive = null;
        $restoreDir = null;
        try {
            $last = $heartbeat->read('backup')['last_success'] ?? null;
            $lastTime = is_string($last) ? strtotime($last) : false;
            if ($lastTime !== false && $lastTime <= time() && time() - $lastTime < max(1, $intervalSeconds)) {
                return ['created' => false, 'archive' => null];
            }
            $heartbeat->started('backup');
            if (!is_dir($this->directory) || !is_writable($this->directory)) {
                throw new RuntimeException('Backup directory is missing or not writable.');
            }
            $archive = rtrim($this->directory, '/') . '/formflow-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.tar';
            $service = new BackupService();
            $service->create($this->root, $archive, $databasePath);
            $restoreDir = sys_get_temp_dir() . '/formflow-verify-' . bin2hex(random_bytes(12));
            $service->restore($archive, $restoreDir);
            $heartbeat->completed('backup', ['failed' => 0]);
            return ['created' => true, 'archive' => $archive];
        } catch (Throwable $exception) {
            if ($archive !== null && is_file($archive)) {
                unlink($archive);
            }
            $heartbeat->failed('backup');
            throw $exception;
        } finally {
            if ($restoreDir !== null && is_dir($restoreDir)) {
                $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($restoreDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($entries as $entry) {
                    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($restoreDir);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
