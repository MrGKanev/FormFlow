<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SubmissionTagsHistoryTest extends TestCase
{
    public function testTagFilterMatchesExactTagsOnlyAndCombinesWithOtherFilters(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $a = $repository->create('contact', ['name' => 'Ada'], null);
        $b = $repository->create('contact', ['name' => 'Bob'], null);
        $c = $repository->create('support', ['name' => 'Cy'], null);
        $repository->updateInternalNotes($a, '', ['urgent', 'vip']);
        $repository->updateInternalNotes($b, 'mentions urgent in a note', ['urgent-later']);
        $repository->updateInternalNotes($c, '', ['urgent']);

        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));

        self::assertSame([$c, $a], $ids($repository->findPaginated(null, null, 1, 20, null, null, null, 'urgent')));
        self::assertSame(2, $repository->count(null, null, null, null, null, 'urgent'));
        self::assertSame([$a], $ids($repository->findPaginated('contact', null, 1, 20, null, null, null, 'urgent')));
        self::assertSame([], $ids($repository->findPaginated(null, null, 1, 20, null, null, null, 'urg')));
        self::assertSame([$a], $ids($repository->findPaginated(null, null, 1, 20, 'Ada', null, null, 'urgent')));
        self::assertSame([$a], $ids(iterator_to_array($repository->iterateForExport(null, null, null, null, null, 'vip'), false)));
    }

    public function testTagFilterTreatsQuotesWildcardsAndUnicodeLiterally(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $a = $repository->create('contact', ['name' => 'Ada'], null);
        $b = $repository->create('contact', ['name' => 'Bob'], null);
        $repository->updateInternalNotes($a, '', ['100%', 'say "hi"', 'ünï']);
        $repository->updateInternalNotes($b, '', ['1000']);

        self::assertSame(1, $repository->count(null, null, null, null, null, '100%'));
        self::assertSame(1, $repository->count(null, null, null, null, null, 'say "hi"'));
        self::assertSame(1, $repository->count(null, null, null, null, null, 'ünï'));
        self::assertSame(0, $repository->count(null, null, null, null, null, '1_0%'));
    }

    public function testChangeTagReportsOnlyRowsThatChangedAndKeepsNotes(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $a = $repository->create('contact', ['name' => 'Ada'], null);
        $b = $repository->create('contact', ['name' => 'Bob'], null);
        $full = $repository->create('contact', ['name' => 'Full'], null);
        $repository->updateInternalNotes($a, 'keep me', ['lead']);
        $repository->updateInternalNotes($b, '', ['lead', 'vip']);
        $repository->updateInternalNotes($full, '', ['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10']);

        self::assertSame([$a], $repository->changeTag([$a, $b, $full, 9999], 'vip', true));
        self::assertSame(['lead', 'vip'], json_decode($repository->find($a)['internal_tags'], true));
        self::assertSame('keep me', $repository->find($a)['internal_notes']);
        self::assertCount(10, json_decode($repository->find($full)['internal_tags'], true));

        self::assertSame([$a, $b], $repository->changeTag([$a, $b, $full], 'lead', false));
        self::assertSame(['vip'], json_decode($repository->find($a)['internal_tags'], true));
        self::assertSame([], $repository->changeTag([$a, $b], 'lead', false));
        // The search index stays in sync.
        self::assertSame(2, $repository->count(null, null, 'vip'));
        self::assertSame(0, $repository->count(null, null, 'lead'));
    }

    public function testHistoryIsRecordedPerSubmissionOldestFirstAndRemovedWithTheSubmission(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $a = $repository->create('contact', ['name' => 'Ada'], null);
        $b = $repository->create('contact', ['name' => 'Bob'], null);

        $repository->recordHistory($a, 'admin', 'reviewed', 'Marked reviewed.');
        $repository->recordHistory($a, 'alice', 'approval', 'pending -> approved');
        $repository->recordHistory($b, 'admin', 'reviewed', 'Marked reviewed.');

        $history = $repository->history($a);
        self::assertSame(['admin', 'alice'], array_column($history, 'actor'));
        self::assertSame(['reviewed', 'approval'], array_column($history, 'event'));
        self::assertSame('pending -> approved', $history[1]['detail']);
        self::assertNotSame('', (string) $history[0]['created_at']);
        self::assertCount(1, $repository->history($b));

        $repository->delete($a);
        self::assertSame([], $repository->history($a));
        $repository->deleteMany([$b]);
        self::assertSame([], $repository->history($b));
    }

    public function testHistoryTableCreationIsIdempotentAcrossRepeatedInitialisation(): void
    {
        $path = sys_get_temp_dir() . '/formflow-history-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $first = new SqliteSubmissionRepository($path);
            $id = $first->create('contact', ['name' => 'Ada'], null);
            $first->recordHistory($id, 'admin', 'reviewed', 'x');
            $second = new SqliteSubmissionRepository($path);
            self::assertCount(1, $second->history($id));
        } finally {
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
