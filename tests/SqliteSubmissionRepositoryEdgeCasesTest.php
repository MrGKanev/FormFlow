<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SqliteSubmissionRepositoryEdgeCasesTest extends TestCase
{
    private SqliteSubmissionRepository $repo;

    protected function setUp(): void
    {
        $this->repo = new SqliteSubmissionRepository(':memory:');
    }

    /** @return list<int> */
    private function ids(array $rows): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function testUnicodePayloadRoundTripsAndIsSearchable(): void
    {
        $id = $this->repo->create('contact', ['message' => 'Здравейте, търся оферта 📨 日本語'], 'h');
        $this->repo->create('contact', ['message' => 'unrelated'], 'h');

        $this->assertSame('Здравейте, търся оферта 📨 日本語', json_decode($this->repo->find($id)['payload'], true)['message']);
        $this->assertSame([$id], $this->ids($this->repo->findPaginated(null, null, 1, 10, 'оферта')));
        $this->assertSame([$id], $this->ids($this->repo->findPaginated(null, null, 1, 10, '📨')));
        $this->assertSame([$id], $this->ids($this->repo->findPaginated(null, null, 1, 10, '日本')));
    }

    public function testSearchTreatsLikeWildcardsAndBackslashesLiterally(): void
    {
        $percent = $this->repo->create('contact', ['message' => 'discount 100% today'], 'h');
        $underscore = $this->repo->create('contact', ['message' => 'snake_case_name'], 'h');
        $slash = $this->repo->create('contact', ['message' => 'C:\\temp\\file'], 'h');
        $plain = $this->repo->create('contact', ['message' => 'discount 100 percent snakeXcaseXname'], 'h');

        $this->assertSame([$percent], $this->ids($this->repo->findPaginated(null, null, 1, 10, '100%')));
        $this->assertSame([$underscore], $this->ids($this->repo->findPaginated(null, null, 1, 10, 'snake_case')));
        $this->assertSame([$slash], $this->ids($this->repo->findPaginated(null, null, 1, 10, 'C:\\\\temp')));
        $this->assertNotContains($plain, $this->ids($this->repo->findPaginated(null, null, 1, 10, '%%%')));
    }

    public function testSqlInjectionAttemptsAreInertInEveryFilter(): void
    {
        $id = $this->repo->create('contact', ['message' => 'hello'], 'h');
        $evil = "x' OR '1'='1'; DROP TABLE submissions;--";

        $this->assertSame([], $this->repo->findPaginated($evil, null, 1, 10));
        $this->assertSame([], $this->repo->findPaginated(null, $evil, 1, 10));
        $this->assertSame([], $this->repo->findPaginated(null, null, 1, 10, $evil));
        $this->assertSame([], $this->repo->findPaginated(null, null, 1, 10, null, $evil, $evil, $evil));
        $this->assertSame(0, $this->repo->count($evil, null));
        $this->assertSame(1, $this->repo->count(null, null), 'The table must survive.');
        $this->assertNotNull($this->repo->find($id));
    }

    public function testLargePayloadIsStoredIntact(): void
    {
        $message = str_repeat('Ж', 500_000);
        $id = $this->repo->create('contact', ['message' => $message], 'h');

        $this->assertSame($message, json_decode($this->repo->find($id)['payload'], true)['message']);
    }

    public function testPaginationClampsPageAndPerPageAndOrdersNewestFirst(): void
    {
        $created = [];
        for ($i = 0; $i < 5; $i++) {
            $created[] = $this->repo->create('contact', ['n' => $i], 'h');
        }
        $newestFirst = array_reverse($created);

        $this->assertSame($newestFirst, $this->ids($this->repo->findPaginated(null, null, 0, 10)));
        $this->assertSame($newestFirst, $this->ids($this->repo->findPaginated(null, null, -4, 10)));
        $this->assertSame([$newestFirst[0]], $this->ids($this->repo->findPaginated(null, null, 1, 0)));
        $this->assertSame([$newestFirst[2], $newestFirst[3]], $this->ids($this->repo->findPaginated(null, null, 2, 2)));
        $this->assertSame([], $this->repo->findPaginated(null, null, 99, 10));
    }

    public function testCountMatchesPaginatedAndExportResultsForCombinedFilters(): void
    {
        $this->repo->create('contact', ['message' => 'alpha'], 'h', 'sent');
        $this->repo->create('contact', ['message' => 'alpha beta'], 'h', 'failed');
        $this->repo->create('support', ['message' => 'alpha'], 'h', 'sent');

        foreach ([[null, null, null], ['contact', null, null], ['contact', 'sent', null], [null, 'sent', 'alpha'], ['support', 'failed', null], [null, null, 'beta']] as [$form, $status, $search]) {
            $expected = $this->repo->count($form, $status, $search);

            $this->assertCount($expected, $this->repo->findPaginated($form, $status, 1, 100, $search), json_encode([$form, $status, $search]));
            $this->assertCount($expected, iterator_to_array($this->repo->iterateForExport($form, $status, $search), false), json_encode([$form, $status, $search]));
        }
    }

    public function testBlankSearchAndDateFiltersAreIgnored(): void
    {
        $this->repo->create('contact', ['message' => 'a'], 'h');

        $this->assertSame(1, $this->repo->count(null, null, '   ', '  ', ''));
        $this->assertSame(1, $this->repo->count(null, null, null, null, null, ''));
    }

    public function testDateRangeIsInclusiveOfBothDays(): void
    {
        $this->repo->create('contact', ['message' => 'today'], 'h');
        $today = gmdate('Y-m-d');
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $tomorrow = gmdate('Y-m-d', time() + 86400);

        $this->assertSame(1, $this->repo->count(null, null, null, $today, $today));
        $this->assertSame(1, $this->repo->count(null, null, null, $yesterday, $tomorrow));
        $this->assertSame(0, $this->repo->count(null, null, null, $tomorrow, null));
        $this->assertSame(0, $this->repo->count(null, null, null, null, $yesterday));
    }

    public function testTagFilterIsExactAndNotFooledByNotesOrSimilarTags(): void
    {
        $urgent = $this->repo->create('contact', ['message' => 'a'], 'h');
        $later = $this->repo->create('contact', ['message' => 'b'], 'h');
        $mention = $this->repo->create('contact', ['message' => 'c'], 'h');
        $this->repo->updateInternalNotes($urgent, '', ['urgent']);
        $this->repo->updateInternalNotes($later, '', ['urgent-later']);
        $this->repo->updateInternalNotes($mention, 'this is "urgent" in a note', []);

        $this->assertSame([$urgent], $this->ids($this->repo->findPaginated(null, null, 1, 10, null, null, null, 'urgent')));
        $this->assertSame([$later], $this->ids($this->repo->findPaginated(null, null, 1, 10, null, null, null, 'urgent-later')));
        $this->assertSame(0, $this->repo->count(null, null, null, null, null, 'urg'));
    }

    public function testDeleteManyWithEmptyAndUnknownIdsIsHarmless(): void
    {
        $id = $this->repo->create('contact', ['message' => 'keep'], 'h');

        $this->repo->deleteMany([]);
        $this->repo->deleteMany([999_999]);

        $this->assertNotNull($this->repo->find($id));
        $this->assertNull($this->repo->find(999_999));
        $this->assertSame([], $this->repo->findByIds([]));
    }
}
