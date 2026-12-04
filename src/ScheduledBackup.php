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
        if (!is_dir($runtime) && !@mkdir($runtime, 0770, true) && !is_dir($runtime)) {
            throw new RuntimeException('Cannot create backup status directory.');
        }
        $lock = fopen($runtime . '/scheduled-backup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock scheduled backup.');
        }
        $heartbeat = new WorkerHeartbeat($this->root);
        $archive = null;
        $pending = null;
        $published = false;
        $restoreDir = null;
        $workDir = $runtime . '/scheduled-backup-work';
        try {
            if (!is_dir($this->directory) || !is_writable($this->directory)) {
                throw new RuntimeException('Backup directory is missing or not writable.');
            }
            if (is_link($workDir) || (!is_dir($workDir) && !mkdir($workDir, 0700)) || !is_writable($workDir)) {
                throw new RuntimeException('Cannot create private backup work directory.');
            }
            // The scheduler lock makes it safe to remove private work left by
            // an interrupted run before starting the next one.
            $workEntries = scandir($workDir);
            if ($workEntries === false) {
                throw new RuntimeException('Cannot inspect backup work directory.');
            }
            foreach ($workEntries as $entry) {
                $path = $workDir . '/' . $entry;
                if (preg_match('/^formflow-snapshot-[a-zA-Z0-9]+$/D', $entry) && (is_file($path) || is_link($path))) {
                    unlink($path);
                } elseif (preg_match('/^restore-[a-f0-9]{24}$/D', $entry) && is_dir($path) && !is_link($path)) {
                    self::removeDirectory($path);
                }
            }
            // A killed process cannot execute finally. Remove only our own
            // unpublished archives while holding the same scheduling lock.
            $entries = scandir($this->directory);
            if ($entries === false) {
                throw new RuntimeException('Cannot inspect backup directory.');
            }
            foreach ($entries as $entry) {
                if (!preg_match('/^\.formflow-incomplete-[a-f0-9]{24}\.tar$/D', $entry)) {
                    continue;
                }
                $stale = rtrim($this->directory, '/') . '/' . $entry;
                if (is_file($stale) || is_link($stale)) {
                    unlink($stale);
                }
            }
            $last = $heartbeat->read('backup')['last_success'] ?? null;
            $lastTime = is_string($last) ? strtotime($last) : false;
            if ($lastTime !== false && $lastTime <= time() && time() - $lastTime < max(1, $intervalSeconds)) {
                return ['created' => false, 'archive' => null];
            }
            $heartbeat->started('backup');
            $archive = rtrim($this->directory, '/') . '/formflow-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.tar';
            $pending = rtrim($this->directory, '/') . '/.formflow-incomplete-' . bin2hex(random_bytes(12)) . '.tar';
            $service = new BackupService();
            $service->create($this->root, $pending, $databasePath, $workDir);
            $restoreDir = $workDir . '/restore-' . bin2hex(random_bytes(12));
            $service->restore($pending, $restoreDir);
            if (!link($pending, $archive)) {
                throw new RuntimeException('Cannot publish verified backup.');
            }
            $published = true;
            unlink($pending);
            $pending = null;
            $heartbeat->completed('backup', ['failed' => 0]);
            return ['created' => true, 'archive' => $archive];
        } catch (Throwable $exception) {
            if ($published && $archive !== null && is_file($archive)) {
                unlink($archive);
            }
            if ($pending !== null && is_file($pending)) {
                unlink($pending);
            }
            $heartbeat->failed('backup');
            throw $exception;
        } finally {
            if ($restoreDir !== null && is_dir($restoreDir)) {
                self::removeDirectory($restoreDir);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function removeDirectory(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
