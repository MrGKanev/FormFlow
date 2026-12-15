<?php

declare(strict_types=1);

namespace formflow;

use PDO;
use RuntimeException;

final class SqliteFormRepository implements FormConfigRepositoryInterface
{
    private PDO $pdo;

    public function __construct(string $databasePath)
    {
        $this->pdo = SqliteConnection::open($databasePath);

        $this->createSchema();
    }

    public function all(): array
    {
        $statement = $this->pdo->query('SELECT form_id, config_json FROM forms ORDER BY form_id ASC');
        $forms = [];

        foreach ($statement->fetchAll() as $row) {
            $config = json_decode((string) $row['config_json'], true, flags: JSON_THROW_ON_ERROR);

            if (!is_array($config)) {
                throw new RuntimeException('Stored form config is invalid.');
            }

            $forms[(string) $row['form_id']] = $config;
        }

        return $forms;
    }

    public function create(string $formId, array $config): void
    {
        $this->save($formId, $config, '');
    }

    public function update(string $formId, array $config): void
    {
        $this->save($formId, $config, ' ON CONFLICT(form_id) DO UPDATE SET
                config_json = excluded.config_json,
                updated_at = excluded.updated_at');
    }

    /** @param array<string, mixed> $config */
    private function save(string $formId, array $config, string $onConflict): void
    {
        $now = Clock::nowIso();

        $statement = $this->pdo->prepare(
            'INSERT INTO forms (form_id, config_json, created_at, updated_at)
             VALUES (:form_id, :config_json, :created_at, :updated_at)' . $onConflict
        );

        $statement->execute([
            'form_id' => $formId,
            'config_json' => json_encode(
                $config,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function delete(string $formId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM forms WHERE form_id = :form_id');
        $statement->execute(['form_id' => $formId]);
    }

    public function exists(string $formId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM forms WHERE form_id = :form_id LIMIT 1');
        $statement->execute(['form_id' => $formId]);

        return $statement->fetchColumn() !== false;
    }

    private function createSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS forms (
                form_id TEXT PRIMARY KEY,
                config_json TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
    }
}
