<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportConfig;
use formflow\IncrementalExport;
use PHPUnit\Framework\TestCase;

final class IncrementalExportTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function ops(IncrementalExport $x, array $batch, bool $snapshot = false): array
    {
        return array_map(static fn (array $e): array => [$e['_operation'], $e['_id']], iterator_to_array($x->entries($batch, $snapshot), false));
    }

    public function testDeltaAfterAcknowledgeAndPendingReplay(): void
    {
        $x = new IncrementalExport(':memory:');
        $first = $x->prepare([1 => ['n' => 'a'], 2 => ['n' => 'b']], 'cfg', []);
        self::assertSame([['reset', null], ['upsert', 1], ['upsert', 2]], $this->ops($x, $first));
        $x->acknowledge($first['cursor']);

        $second = $x->prepare([1 => ['n' => 'a2'], 3 => ['n' => 'c']], 'cfg', []);
        self::assertSame([['upsert', 1], ['delete', 2], ['upsert', 3]], $this->ops($x, $second));
        self::assertSame($first['cursor'], $second['base_cursor']);

        // Unacknowledged identical data replays the same cursor; the snapshot file is always full.
        $again = $x->prepare([1 => ['n' => 'a2'], 3 => ['n' => 'c']], 'cfg', []);
        self::assertSame($second['cursor'], $again['cursor']);
        self::assertSame([['reset', null], ['upsert', 1], ['upsert', 3]], $this->ops($x, $again, true));

        $x->acknowledge($again['cursor']);
        $none = $x->prepare([1 => ['n' => 'a2'], 3 => ['n' => 'c']], 'cfg', []);
        // Unchanged data keeps the last delta byte-identical, so no new commit is produced.
        self::assertSame($again['cursor'], $none['cursor']);
        self::assertSame($this->ops($x, $again), $this->ops($x, $none));
    }

    public function testConfigHashChangeResetsIdenticalData(): void
    {
        $x = new IncrementalExport(':memory:');
        $first = $x->prepare([1 => ['name' => 'Public']], 'old', []);
        $x->acknowledge($first['cursor']);
        $batch = $x->prepare([1 => ['name' => 'Public']], 'new', []);
        self::assertSame([['reset', null], ['upsert', 1]], $this->ops($x, $batch));
        self::assertNull($batch['base_cursor']);
        self::assertNotSame($first['cursor'], $batch['cursor']);
    }

    public function testForceResetClearsBaseCursor(): void
    {
        $x = new IncrementalExport(':memory:');
        $first = $x->prepare([1 => ['name' => 'Public']], 'cfg', []);
        $x->acknowledge($first['cursor']);
        $batch = $x->prepare([1 => ['name' => 'Public']], 'cfg', [], forceReset: true);
        self::assertNotSame($first['cursor'], $batch['cursor']);
        $rows = iterator_to_array($x->entries($batch), false);
        self::assertSame(['reset', 'upsert'], array_column($rows, '_operation'));
        self::assertSame([null, null], array_column($rows, '_base_cursor'));
    }

    public function testStaleAcknowledgementPreservesBaseline(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'formflow-checkpoint-');
        try {
            $x = new IncrementalExport($path);
            $first = $x->prepare([1 => ['name' => 'Old']], 'cfg', []);
            $x->acknowledge($first['cursor']);
            $pending = $x->prepare([1 => ['name' => 'New']], 'cfg', []);
            $pdo = new \PDO('sqlite:' . $path);
            $before = $pdo->query('SELECT * FROM baseline')->fetchAll(\PDO::FETCH_ASSOC);
            try {
                $x->acknowledge($first['cursor']);
                self::fail('A stale cursor must be rejected.');
            } catch (\RuntimeException $exception) {
                self::assertSame('Incremental export cursor changed.', $exception->getMessage());
            }
            self::assertSame($before, $pdo->query('SELECT * FROM baseline')->fetchAll(\PDO::FETCH_ASSOC));
            self::assertTrue(json_decode($pdo->query('SELECT data FROM checkpoint')->fetchColumn(), true)['pending']);
            self::assertSame($pending['cursor'], $x->prepare([1 => ['name' => 'New']], 'cfg', [])['cursor']);
        } finally {
            unlink($path);
        }
    }

    public function testMixedOperationsAreOrderedAndDeletesHaveNoPayload(): void
    {
        $x = new IncrementalExport(':memory:');
        $first = $x->prepare([2 => ['name' => 'Old'], 3 => ['name' => 'Deleted']], 'cfg', []);
        $x->acknowledge($first['cursor']);
        $batch = $x->prepare([4 => ['name' => 'Inserted'], 2 => ['name' => 'Updated']], 'cfg', []);
        $rows = iterator_to_array($x->entries($batch), false);
        self::assertSame([['upsert', 2], ['delete', 3], ['upsert', 4]], $this->ops($x, $batch));
        self::assertSame('Updated', $rows[0]['name']);
        self::assertSame('Inserted', $rows[2]['name']);
        self::assertSame(['_operation' => 'delete', '_id' => 3, '_cursor' => $batch['cursor'], '_base_cursor' => $first['cursor']], $rows[1]);
    }

    public function testCheckpointContainsOnlyPublicProjection(): void
    {
        $root = sys_get_temp_dir() . '/formflow-projection-' . bin2hex(random_bytes(6));
        mkdir($root);
        $root = (string) realpath($root);
        try {
            $repository = new \formflow\SqliteSubmissionRepository(':memory:');
            $id = $repository->create('directory', ['name' => 'Public', 'email' => 'secret@example.com', 'upload' => ['relative_path' => '/secret/file']], 'private-ip');
            $repository->setApproval($id, 'approved');
            $state = (new \formflow\FormExportService($root, $repository))->run('directory', ['enabled' => true, 'fields' => ['name'], 'mapping' => ['name' => 'title'], 'mode' => 'incremental']);
            self::assertSame('exported', $state['result']);
            $pdo = new \PDO('sqlite:' . $root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/incremental.sqlite');
            foreach (['current_snapshot', 'operations', 'baseline'] as $table) {
                $rows = $pdo->query('SELECT data FROM ' . $table . ' WHERE id > 0')->fetchAll(\PDO::FETCH_COLUMN);
                self::assertSame([['title' => 'Public']], array_map(static fn (string $data): array => json_decode($data, true), $rows));
            }
        } finally {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testConfigRejectsOverlappingSnapshotAndUnknownMode(): void
    {
        $config = ExportConfig::normalize(['fields' => ['n'], 'mode' => 'incremental', 'filename' => 'a/entries.json']);
        self::assertSame('incremental', $config['mode']);
        self::assertSame('a/entries.snapshot.json', ExportConfig::snapshotFilename('a/entries.json'));
        $this->expectException(\InvalidArgumentException::class);
        ExportConfig::normalize(['fields' => ['n'], 'mode' => 'delta']);
    }
}
