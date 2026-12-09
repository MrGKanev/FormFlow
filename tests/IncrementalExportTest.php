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

    public function testConfigRejectsOverlappingSnapshotAndUnknownMode(): void
    {
        $config = ExportConfig::normalize(['fields' => ['n'], 'mode' => 'incremental', 'filename' => 'a/entries.json']);
        self::assertSame('incremental', $config['mode']);
        self::assertSame('a/entries.snapshot.json', ExportConfig::snapshotFilename('a/entries.json'));
        $this->expectException(\InvalidArgumentException::class);
        ExportConfig::normalize(['fields' => ['n'], 'mode' => 'delta']);
    }
}
