<?php

declare(strict_types=1);

namespace formflow;

use FilesystemIterator;
use PDO;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Restores the newest backup into a scratch directory, checks the restored
 * database and compares its row counts with those recorded at backup time.
 *
 * @phpstan-type VerificationResult array{ok: bool, checked_at: string, archive: string|null, integrity: string|null, tables: array<string, array{expected: int|null, restored: int}>, error: string|null, notification_error?: string}
 */
final class BackupVerifier
{
    public function __construct(
        private readonly string $root,
        private readonly string $directory,
        private readonly ?DeliveryAlertNotifier $notifier = null,
        private readonly string $recipient = ''
    ) {
    }

    public static function alertNotifier(MailSenderInterface $sender, string $root): DeliveryAlertNotifier
    {
        return new DeliveryAlertNotifier(
            $sender,
            $root . '/storage/runtime/backup-alert.json',
            3600,
            'FormFlow backup verification failed',
            'FormFlow backup verification recovered',
            'The newest backup restored and verified successfully.'
        );
    }

    /** @return VerificationResult Failures are reported in the result, not thrown. */
    public function verify(): array
    {
        $result = ['ok' => false, 'checked_at' => Clock::nowIso(), 'archive' => null, 'integrity' => null, 'tables' => [], 'error' => null];
        $work = null;
        try {
            $archive = $this->newestArchive();
            if ($archive === null) {
                throw new RuntimeException('No backup archive found.');
            }
            $result['archive'] = basename($archive);
            $work = $this->workDirectory() . '/restore-' . bin2hex(random_bytes(12));
            (new BackupService())->restore($archive, $work);

            $manifest = (new PharData($archive))['manifest.json']->getContent();
            $manifest = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
            $database = is_array($manifest) && is_string($manifest['database'] ?? null) ? $manifest['database'] : throw new RuntimeException('Invalid backup manifest.');
            $expected = is_array($manifest['tables'] ?? null) ? $manifest['tables'] : null;

            $pdo = new PDO('sqlite:' . $work . '/' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $integrity = $pdo->query('PRAGMA integrity_check');
            $result['integrity'] = $integrity === false ? 'unavailable' : (string) $integrity->fetchColumn();
            unset($pdo);
            if ($result['integrity'] !== 'ok') {
                throw new RuntimeException('Restored database failed integrity check.');
            }

            $mismatches = [];
            foreach (BackupService::tableCounts($work . '/' . $database) as $table => $count) {
                $recorded = $expected !== null && is_int($expected[$table] ?? null) ? $expected[$table] : null;
                $result['tables'][$table] = ['expected' => $recorded, 'restored' => $count];
                if ($recorded !== null && $recorded !== $count) {
                    $mismatches[] = $table . ' (expected ' . $recorded . ', restored ' . $count . ')';
                }
            }
            if ($expected !== null) {
                foreach (array_diff(array_keys($expected), array_keys($result['tables'])) as $missing) {
                    $mismatches[] = $missing . ' (missing after restore)';
                }
            }
            if ($mismatches !== []) {
                throw new RuntimeException('Row count mismatch: ' . implode(', ', $mismatches) . '.');
            }
            $result['ok'] = true;
        } catch (Throwable $exception) {
            $result['error'] = $exception->getMessage();
        } finally {
            if ($work !== null && is_dir($work)) {
                self::removeDirectory($work);
            }
        }

        $this->record($result);
        if ($this->notifier !== null) {
            try {
                $this->notifier->notify([
                    'healthy' => $result['ok'],
                    'checked_at' => $result['checked_at'],
                    'alerts' => $result['ok'] ? [] : ['backup: verification of ' . ($result['archive'] ?? 'the newest backup') . ' failed: ' . $result['error']],
                ], $this->recipient);
            } catch (Throwable $exception) {
                $result['notification_error'] = $exception->getMessage();
            }
        }

        return $result;
    }

    /** @return VerificationResult|null The last recorded result, if any. */
    public static function lastResult(string $root): ?array
    {
        $path = $root . '/storage/runtime/backup-verification.json';
        $state = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($state) || !is_bool($state['ok'] ?? null) || !is_string($state['checked_at'] ?? null)) {
            return null;
        }
        /** @var VerificationResult $state */
        return $state;
    }

    private function newestArchive(): ?string
    {
        $newest = null;
        $newestTime = 0;
        foreach (glob(rtrim($this->directory, '/') . '/formflow-*.tar') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $time = (int) filemtime($path);
            if ($newest === null || $time > $newestTime || ($time === $newestTime && strcmp($path, $newest) > 0)) {
                $newest = $path;
                $newestTime = $time;
            }
        }

        return $newest;
    }

    private function workDirectory(): string
    {
        $work = $this->root . '/storage/runtime/backup-verify-work';
        if (is_link($work) || (!is_dir($work) && !mkdir($work, 0700, true) && !is_dir($work))) {
            throw new RuntimeException('Cannot create private backup verification directory.');
        }

        return $work;
    }

    /** @param VerificationResult $result */
    private function record(array $result): void
    {
        $runtime = $this->root . '/storage/runtime';
        if (!is_dir($runtime) && !mkdir($runtime, 0770, true) && !is_dir($runtime)) {
            return;
        }
        $temporary = tempnam($runtime, 'backup-verification-');
        if ($temporary === false) {
            return;
        }
        $content = json_encode($result, JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $runtime . '/backup-verification.json')) {
            @unlink($temporary);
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
