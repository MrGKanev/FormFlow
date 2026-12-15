<?php

declare(strict_types=1);

namespace formflow;

use PDO;
use RuntimeException;

final class SqliteConnection
{
    public static function open(string $databasePath, bool $foreignKeys = false): PDO
    {
        if ($databasePath !== ':memory:') {
            $directory = dirname($databasePath);

            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create the storage directory.');
            }
        }

        $pdo = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL');

        if ($foreignKeys) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }

        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }
}
