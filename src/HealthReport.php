<?php

declare(strict_types=1);

namespace formflow;

use PDO;
use Throwable;

/**
 * Public health payload for load balancers and uptime monitors. It reports
 * counts, ages and timestamps only: never recipients, paths, errors or secrets.
 */
final class HealthReport
{
    /** Optional sections an operator may switch off. `status`, `service` and `time` are always present. */
    public const SECTIONS = ['database', 'mail_queue', 'webhook_queue', 'backup'];

    /**
     * @param list<string>|null $sections Sections to include; null means all of them.
     * @return array{healthy: bool, body: array<string, mixed>}
     */
    public static function collect(string $databasePath, string $root, ?int $now = null, ?array $sections = null): array
    {
        $now ??= Clock::nowTimestamp();
        /** @var array<string, mixed> $body */
        $body = ['status' => 'ok', 'service' => 'formflow', 'time' => gmdate('c', $now)];
        $healthy = true;

        if ($databasePath === ':memory:' || !is_file($databasePath)) {
            // Fresh install: nothing to probe, and a probe must never create the file.
            $body['database'] = ['status' => 'not_initialized'];
        } else {
            try {
                $pdo = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
                $pdo->exec('PRAGMA busy_timeout = 2000');
                $pdo->exec('PRAGMA query_only = 1');
                $body['database'] = ['status' => 'ok'];
                $body['mail_queue'] = self::queue($pdo, 'submissions', 'pending_mail', $now, true);
                $body['webhook_queue'] = self::queue($pdo, 'webhook_deliveries', 'pending', $now, false);
            } catch (Throwable $exception) {
                error_log('Health check database failure: ' . $exception->getMessage());
                $healthy = false;
                $body['status'] = 'degraded';
                $body['database'] = ['status' => 'unavailable'];
                unset($body['mail_queue'], $body['webhook_queue']);
            }
        }

        $body['backup'] = self::backup($root);

        // Hiding a section never hides the failure: status and the HTTP code above still reflect it.
        foreach (self::SECTIONS as $section) {
            if ($sections !== null && !in_array($section, $sections, true)) {
                unset($body[$section]);
            }
        }

        return ['healthy' => $healthy, 'body' => $body];
    }

    /** @return array<string, int|null> */
    private static function queue(PDO $pdo, string $table, string $pendingStatus, int $now, bool $withFailed): array
    {
        $exists = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
        $exists->execute(['name' => $table]);
        $result = ['pending' => 0];
        if ($withFailed) {
            $result['failed'] = 0;
        }
        $result['oldest_pending_age_seconds'] = null;
        if ($exists->fetchColumn() === false) {
            return $result;
        }

        // Table names are constants above, never request input.
        $statement = $pdo->prepare("SELECT COUNT(*) AS total, MIN(created_at) AS oldest FROM {$table} WHERE status = :status");
        $statement->execute(['status' => $pendingStatus]);
        $row = $statement->fetch();
        $result['pending'] = (int) $row['total'];
        $oldest = is_string($row['oldest']) ? strtotime($row['oldest']) : false;
        $result['oldest_pending_age_seconds'] = $oldest === false ? null : max(0, $now - $oldest);
        if ($withFailed) {
            $failed = $pdo->query("SELECT COUNT(*) FROM {$table} WHERE status = 'failed'");
            $result['failed'] = $failed === false ? 0 : (int) $failed->fetchColumn();
        }

        return $result;
    }

    /** @return array{last_success_at: string|null, verification: string, verified_at: string|null} */
    private static function backup(string $root): array
    {
        $success = (new WorkerHeartbeat($root))->read('backup')['last_success'] ?? null;
        $verification = BackupVerifier::lastResult($root);

        return [
            'last_success_at' => is_string($success) ? $success : null,
            'verification' => $verification === null ? 'unknown' : ($verification['ok'] ? 'ok' : 'failed'),
            'verified_at' => $verification['checked_at'] ?? null,
        ];
    }
}
