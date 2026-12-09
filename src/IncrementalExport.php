<?php

declare(strict_types=1);

namespace formflow;

use PDO;
use RuntimeException;
use Throwable;

/** Private checkpoint contains only public projections, never the source payload. */
final class IncrementalExport
{
    private PDO $pdo;

    public function __construct(string $path)
    {
        $this->pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        foreach (['baseline', 'current_snapshot', 'next_snapshot'] as $table) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (id INTEGER PRIMARY KEY, checksum TEXT NOT NULL, data TEXT NOT NULL)');
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS operations (id INTEGER PRIMARY KEY, operation TEXT NOT NULL, data TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS checkpoint (id INTEGER PRIMARY KEY CHECK(id = 1), data TEXT NOT NULL)');
    }

    /** @param iterable<int, array<string, mixed>> $entries
     * @param array<string, int> $revisions
     * @return array<string, mixed> */
    public function prepare(iterable $entries, string $configHash, array $revisions, bool $forceReset = false): array
    {
        $this->pdo->beginTransaction();
        try {
            $metadata = json_decode((string) ($this->pdo->query('SELECT data FROM checkpoint WHERE id = 1')->fetchColumn() ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
            $this->pdo->exec('DELETE FROM next_snapshot');
            $insert = $this->pdo->prepare('INSERT INTO next_snapshot (id, checksum, data) VALUES (?, ?, ?)');
            foreach ($entries as $id => $entry) {
                $data = json_encode((object) $entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $insert->execute([$id, hash('sha256', $data), $data]);
            }
            $sameConfig = !$forceReset && ($metadata['config_hash'] ?? null) === $configHash;
            $sameSnapshot = !$this->different('current_snapshot');
            if ($sameConfig && !empty($metadata['pending']) && $sameSnapshot) {
                $metadata['revisions'] = $revisions;
                $this->pdo->exec('DELETE FROM next_snapshot');
                $this->save($metadata);
                $this->pdo->commit();
                return $metadata;
            }
            // A superseded partial delivery must reset every consumer, including targets that applied it.
            $reset = !$sameConfig || !empty($metadata['pending']);
            $changed = $reset || $this->different('baseline');
            if ($changed) {
                $this->pdo->exec('DELETE FROM operations');
                if ($reset) {
                    $this->pdo->exec("INSERT INTO operations (id, operation, data) VALUES (0, 'reset', '{}')");
                    $this->pdo->exec("INSERT INTO operations SELECT id, 'upsert', data FROM next_snapshot");
                } else {
                    $this->pdo->exec("INSERT INTO operations SELECT n.id, 'upsert', n.data FROM next_snapshot n LEFT JOIN baseline b ON b.id = n.id WHERE b.id IS NULL OR b.checksum != n.checksum");
                    $this->pdo->exec("INSERT INTO operations SELECT b.id, 'delete', '{}' FROM baseline b LEFT JOIN next_snapshot n ON n.id = b.id WHERE n.id IS NULL");
                }
                $hash = hash_init('sha256');
                hash_update($hash, $configHash . ($metadata['cursor'] ?? ''));
                foreach ($this->pdo->query('SELECT id, operation, data FROM operations ORDER BY id') as $row) {
                    hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
                }
                $metadata = ['config_hash' => $configHash, 'base_cursor' => $reset ? null : $metadata['cursor'], 'cursor' => hash_final($hash), 'pending' => true];
            }
            $this->pdo->exec('DELETE FROM current_snapshot');
            $this->pdo->exec('INSERT INTO current_snapshot SELECT * FROM next_snapshot');
            $this->pdo->exec('DELETE FROM next_snapshot');
            $metadata['revisions'] = $revisions;
            $metadata['snapshot_count'] = (int) $this->pdo->query('SELECT COUNT(*) FROM current_snapshot')->fetchColumn();
            $this->save($metadata);
            $this->pdo->commit();
            return $metadata;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $batch
     * @return iterable<array<string, mixed>> */
    public function entries(array $batch, bool $snapshot = false): iterable
    {
        if ($snapshot) {
            yield $this->operation(0, 'reset', [], $batch, true);
            $statement = $this->pdo->query("SELECT id, 'upsert' AS operation, data FROM current_snapshot ORDER BY id");
        } else {
            $statement = $this->pdo->query('SELECT id, operation, data FROM operations ORDER BY id');
        }
        while (($row = $statement->fetch()) !== false) {
            yield $this->operation((int) $row['id'], (string) $row['operation'], json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR), $batch, $snapshot);
        }
    }

    public function acknowledge(string $cursor): void
    {
        $this->pdo->beginTransaction();
        try {
            $metadata = json_decode((string) $this->pdo->query('SELECT data FROM checkpoint WHERE id = 1')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
            if (($metadata['cursor'] ?? null) !== $cursor) {
                throw new RuntimeException('Incremental export cursor changed.');
            }
            $this->pdo->exec('DELETE FROM baseline');
            $this->pdo->exec('INSERT INTO baseline SELECT * FROM current_snapshot');
            $metadata['pending'] = false;
            $this->save($metadata);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function different(string $table): bool
    {
        return (bool) $this->pdo->query('SELECT EXISTS(SELECT 1 FROM next_snapshot n LEFT JOIN ' . $table . ' b ON b.id = n.id WHERE b.id IS NULL OR b.checksum != n.checksum)
            OR EXISTS(SELECT 1 FROM ' . $table . ' b LEFT JOIN next_snapshot n ON n.id = b.id WHERE n.id IS NULL)')->fetchColumn();
    }

    /** @param array<string, mixed> $data
     * @param array<string, mixed> $batch
     * @return array<string, mixed> */
    private function operation(int $id, string $operation, array $data, array $batch, bool $snapshot): array
    {
        return ['_operation' => $operation, '_id' => $id === 0 ? null : $id, '_cursor' => $batch['cursor'], '_base_cursor' => $snapshot ? null : $batch['base_cursor']] + $data;
    }

    /** @param array<string, mixed> $metadata */
    private function save(array $metadata): void
    {
        $statement = $this->pdo->prepare('INSERT INTO checkpoint (id, data) VALUES (1, ?) ON CONFLICT(id) DO UPDATE SET data = excluded.data');
        $statement->execute([json_encode($metadata, JSON_THROW_ON_ERROR)]);
    }
}
