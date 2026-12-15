<?php

declare(strict_types=1);

namespace formflow;

use PDO;

final class SqliteAuditLogRepository implements AuditLogRepositoryInterface
{
    private PDO $pdo;

    public function __construct(string $databasePath)
    {
        $this->pdo = SqliteConnection::open($databasePath);
        $this->createSchema();
    }

    public function record(?string $username, string $action, string $detail): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_log (username, action, detail, created_at)
             VALUES (:username, :action, :detail, :created_at)'
        );

        $statement->execute([
            'username' => $username,
            'action' => $action,
            'detail' => mb_substr($detail, 0, 1000),
            'created_at' => Clock::nowIso(),
        ]);
    }

    public function list(int $limit = 100, int $offset = 0): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM audit_log ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $statement->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    }

    private function createSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT,
                action TEXT NOT NULL,
                detail TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
        );

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_log_created_at ON audit_log(created_at)');
    }
}
