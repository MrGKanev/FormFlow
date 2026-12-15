<?php

declare(strict_types=1);

namespace formflow\Tests;

use PDO;
use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SqliteSubmissionRepositoryTest extends TestCase
{
    public function testCreateStoresSubmissionAndReturnsId(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $id = $repository->create('contact', ['name' => 'Ada'], 'hash123');

        $row = $repository->find($id);

        $this->assertNotNull($row);
        $this->assertSame('contact', $row['form_id']);
        $this->assertSame('received', $row['status']);
        $this->assertSame(['name' => 'Ada'], json_decode($row['payload'], true));
    }

    public function testMarkSentUpdatesStatusAndSentAt(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['name' => 'Ada'], 'hash123');

        $repository->markSent($id);

        $row = $repository->find($id);

        $this->assertSame('sent', $row['status']);
        $this->assertNotNull($row['sent_at']);
    }

    public function testMarkFailedUpdatesStatusAndErrorMessage(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['name' => 'Ada'], 'hash123');

        $repository->markFailed($id, 'SMTP down');

        $row = $repository->find($id);

        $this->assertSame('failed', $row['status']);
        $this->assertSame('SMTP down', $row['error_message']);
    }

    public function testSuccessfulClaimsRecordAttemptsWithoutUpdatingFailedClaims(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', [], null, 'pending_mail');

        $this->assertNull($repository->find($id)['mail_attempted_at']);
        $this->assertTrue($repository->claim($id, 'pending_mail'));
        $attemptedAt = $repository->find($id)['mail_attempted_at'];
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/', $attemptedAt);
        $this->assertFalse($repository->claim($id, 'pending_mail'));
        $this->assertSame($attemptedAt, $repository->find($id)['mail_attempted_at']);
    }

    public function testCreateAcceptsCustomStatus(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $id = $repository->create('contact', [], 'hash123', 'blocked_spam');

        $row = $repository->find($id);

        $this->assertSame('blocked_spam', $row['status']);
    }

    public function testFindReturnsNullForMissingId(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $this->assertNull($repository->find(999));
    }

    public function testFindPaginatedReturnsMostRecentFirst(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $repository->create('contact', ['n' => '1'], null);
        $repository->create('contact', ['n' => '2'], null);
        $repository->create('contact', ['n' => '3'], null);

        $rows = $repository->findPaginated(null, null, 1, 2);

        $this->assertCount(2, $rows);
        $this->assertSame(3, $rows[0]['id']);
        $this->assertSame(2, $rows[1]['id']);
    }

    public function testFindPaginatedSecondPageReturnsRemainder(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $repository->create('contact', ['n' => '1'], null);
        $repository->create('contact', ['n' => '2'], null);
        $repository->create('contact', ['n' => '3'], null);

        $rows = $repository->findPaginated(null, null, 2, 2);

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['id']);
    }

    public function testFindPaginatedFiltersByFormId(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $repository->create('contact', [], null);
        $repository->create('support', [], null);

        $rows = $repository->findPaginated('support', null, 1, 10);

        $this->assertCount(1, $rows);
        $this->assertSame('support', $rows[0]['form_id']);
    }

    public function testFindPaginatedFiltersByStatus(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $repository->create('contact', [], null, 'blocked_spam');
        $repository->create('contact', [], null, 'received');

        $rows = $repository->findPaginated(null, 'blocked_spam', 1, 10);

        $this->assertCount(1, $rows);
        $this->assertSame('blocked_spam', $rows[0]['status']);
    }

    public function testCountRespectsFilters(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');

        $repository->create('contact', [], null, 'received');
        $repository->create('contact', [], null, 'blocked_spam');
        $repository->create('support', [], null, 'received');

        $this->assertSame(3, $repository->count(null, null));
        $this->assertSame(2, $repository->count('contact', null));
        $this->assertSame(1, $repository->count(null, 'blocked_spam'));
    }

    public function testSearchMatchesSubstringInsidePayloadWord(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['email' => 'ada@example.com'], null);
        $repository->create('contact', ['email' => 'bob@other.test'], null);

        $rows = $repository->findPaginated(null, null, 1, 10, search: 'xamp');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('ada@example.com', $rows[0]['payload']);
    }

    public function testSearchMatchesFormIdAndStatus(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('newsletter', [], null, 'received');
        $repository->create('contact', [], null, 'blocked_spam');

        $this->assertCount(1, $repository->findPaginated(null, null, 1, 10, search: 'newsletter'));
        $this->assertCount(1, $repository->findPaginated(null, null, 1, 10, search: 'blocked_spam'));
    }

    public function testSearchReflectsErrorMessageAfterMarkFailed(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', [], null);

        $this->assertCount(0, $repository->findPaginated(null, null, 1, 10, search: 'SMTP down'));

        $repository->markFailed($id, 'SMTP down');

        $this->assertCount(1, $repository->findPaginated(null, null, 1, 10, search: 'SMTP down'));
    }

    public function testSearchExcludesDeletedSubmissions(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['name' => 'Ada Lovelace'], null);

        $repository->delete($id);

        $this->assertCount(0, $repository->findPaginated(null, null, 1, 10, search: 'Lovelace'));
    }

    public function testDeleteRemovesStoredUploadFiles(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-repository-upload-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $path = $directory . '/stored-file.pdf';
        file_put_contents($path, 'pdf');
        $repository = new SqliteSubmissionRepository(':memory:', $directory);
        $id = $repository->create('contact', [
            'attachment' => [
                'type' => 'upload',
                'original_name' => 'document.pdf',
                'stored_name' => 'stored-file.pdf',
            ],
        ], null);

        try {
            $repository->delete($id);

            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testDeleteOlderThanRemovesStoredUploadFiles(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-repository-upload-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $databasePath = $directory . '/submissions.sqlite';
        $uploadDirectory = $directory . '/uploads';
        mkdir($uploadDirectory);
        $uploadPath = $uploadDirectory . '/stored-file.pdf';
        file_put_contents($uploadPath, 'pdf');
        $repository = new SqliteSubmissionRepository($databasePath, $uploadDirectory);
        $id = $repository->create('contact', [
            'attachment' => [
                'type' => 'upload',
                'original_name' => 'document.pdf',
                'stored_name' => 'stored-file.pdf',
            ],
        ], null);
        $pdo = new PDO('sqlite:' . $databasePath);
        $statement = $pdo->prepare('UPDATE submissions SET created_at = :created_at WHERE id = :id');
        $statement->execute(['created_at' => gmdate('c', time() - (200 * 86400)), 'id' => $id]);

        try {
            $this->assertSame(1, $repository->deleteOlderThan(180));
            $this->assertFileDoesNotExist($uploadPath);
        } finally {
            foreach (glob($uploadDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }

            if (is_dir($uploadDirectory)) {
                rmdir($uploadDirectory);
            }

            foreach (glob($directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testMarkReviewedIsVisibleInDeliveryLog(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['name' => 'Ada'], null);

        $repository->markReviewed($id);

        $this->assertNotNull($repository->find($id)['reviewed_at']);
        $this->assertSame($id, $repository->deliveryLog()[0]['id']);
        $this->assertNotNull($repository->deliveryLog()[0]['reviewed_at']);
    }

    public function testFindByIdsIgnoresDuplicatesAndInvalidIds(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $first = $repository->create('contact', ['name' => 'Ada'], null);
        $second = $repository->create('support', ['name' => 'Grace'], null);

        $rows = $repository->findByIds([$first, 0, -1, $second, $first, 999]);

        $this->assertSame([$second, $first], array_column($rows, 'id'));
        $this->assertSame([], $repository->findByIds([0, -1]));
    }

    public function testIterateForExportAppliesSearchAndStatusFilters(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['email' => 'ada@example.com'], null, 'received');
        $repository->create('contact', ['email' => 'ada@example.com'], null, 'failed');
        $repository->create('support', ['email' => 'ada@example.com'], null, 'received');

        $rows = iterator_to_array($repository->iterateForExport('contact', 'received', 'ada@example.com'), false);

        $this->assertCount(1, $rows);
        $this->assertSame('contact', $rows[0]['form_id']);
        $this->assertSame('received', $rows[0]['status']);
    }

    public function testPeopleCountsRespectPeriodAndIncludeEveryForm(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'formflow-counts-');
        try {
            $repository = new SqliteSubmissionRepository($database);
            $oldId = $repository->create('old', ['email' => 'old@example.com'], null);
            $pdo = new PDO('sqlite:' . $database);
            $statement = $pdo->prepare('UPDATE submissions SET created_at = :date WHERE id = :id');
            $statement->execute(['date' => gmdate('c', time() - 15 * 86400), 'id' => $oldId]);
            for ($i = 0; $i < 10; $i++) {
                $repository->create('form-' . $i, ['email' => 'shared@example.com'], null);
            }
            $week = $repository->analyticsOverview(7);
            $this->assertCount(10, $week['forms']);
            $this->assertSame(1, $week['summary']['unique_emails']);
            $this->assertSame(10, array_sum(array_column($week['forms'], 'unique_emails')));
            $this->assertSame(2, $repository->analyticsOverview(30)['summary']['unique_emails']);
        } finally {
            unset($statement, $pdo, $repository);
            foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testAnalyticsOverviewReturnsReconciledMetricsAndDailyTrend(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $sent = $repository->create('contact', [], null);
        $repository->markSent($sent);
        $repository->create('contact', [], null, 'failed');
        $repository->create('support', [], null, 'blocked_spam');

        $analytics = $repository->analyticsOverview(7);

        $this->assertSame(3, $analytics['summary']['total']);
        $this->assertSame(1, $analytics['summary']['sent']);
        $this->assertSame(1, $analytics['summary']['failed']);
        $this->assertSame(1, $analytics['summary']['blocked']);
        $this->assertSame(50.0, $analytics['summary']['delivery_rate']);
        $this->assertCount(7, $analytics['trend']);
        $this->assertSame(3, array_sum(array_column($analytics['trend'], 'total')));
        $this->assertSame('contact', $analytics['forms'][0]['form_id']);
    }

    public function testAnalyticsOverviewCanFilterOneForm(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', [], null);
        $repository->create('support', [], null);

        $analytics = $repository->analyticsOverview(30, 'support');

        $this->assertSame(1, $analytics['summary']['total']);
        $this->assertSame('support', $analytics['forms'][0]['form_id']);
    }

    public function testRetentionDeletesEveryBatchAndPreservesFreshRecordsAndUploads(): void
    {
        $root = sys_get_temp_dir() . '/formflow-retention-' . bin2hex(random_bytes(6));
        mkdir($root);
        $repository = new SqliteSubmissionRepository(':memory:', $root);
        $pdo = (new \ReflectionProperty($repository, 'pdo'))->getValue($repository);
        $oldIds = [];
        try {
            for ($i = 0; $i < 101; $i++) {
                file_put_contents($root . '/old-' . $i, 'old');
                $oldIds[] = $repository->create('contact', ['file' => ['type' => 'upload', 'stored_name' => 'old-' . $i]], null);
            }
            $pdo->exec("UPDATE submissions SET created_at = '2000-01-01T00:00:00+00:00'");
            file_put_contents($root . '/fresh', 'keep');
            $fresh = $repository->create('contact', ['file' => ['type' => 'upload', 'stored_name' => 'fresh']], null);
            self::assertSame(101, $repository->deleteOlderThan(180));
            self::assertSame(1, $repository->count(null, null));
            self::assertSame($fresh, $repository->find($fresh)['id']);
            foreach ($oldIds as $id) {
                self::assertNull($repository->find($id));
            }
            self::assertSame([$root . '/fresh'], glob($root . '/*'));
            self::assertSame('keep', file_get_contents($root . '/fresh'));
            self::assertSame(0, $repository->deleteOlderThan(180));
        } finally {
            foreach (glob($root . '/*') as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public function testBulkDeletionRemovesOnlySelectedRecordsAndTheirUploads(): void
    {
        $root = sys_get_temp_dir() . '/formflow-bulk-delete-' . bin2hex(random_bytes(6));
        mkdir($root);
        $repository = new SqliteSubmissionRepository(':memory:', $root);
        $ids = [];
        try {
            foreach (['first', 'keep', 'last'] as $name) {
                file_put_contents($root . '/' . $name, $name);
                $ids[] = $repository->create('contact', ['file' => ['type' => 'upload', 'stored_name' => $name]], null);
            }
            $repository->deleteMany([$ids[0], $ids[2], $ids[0], 0, -1, 999]);
            self::assertNull($repository->find($ids[0]));
            self::assertNull($repository->find($ids[2]));
            self::assertSame($ids[1], $repository->find($ids[1])['id']);
            self::assertSame(1, $repository->count(null, null));
            self::assertFileDoesNotExist($root . '/first');
            self::assertFileDoesNotExist($root . '/last');
            self::assertSame('keep', file_get_contents($root . '/keep'));
        } finally {
            foreach (glob($root . '/*') as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public function testBulkDeletionWithMalformedUploadMetadataPreservesOtherFiles(): void
    {
        $root = sys_get_temp_dir() . '/formflow-delete-metadata-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/1', 'keep');
        file_put_contents($root . '/valid', 'delete');
        $repository = new SqliteSubmissionRepository(':memory:', $root);
        $malformed = $repository->create('contact', ['file' => ['type' => 'upload', 'stored_name' => true]], null);
        $valid = $repository->create('contact', ['file' => ['type' => 'upload', 'stored_name' => 'valid']], null);
        try {
            $repository->deleteMany([$malformed, $valid]);
            self::assertSame(0, $repository->count(null, null));
            self::assertFileExists($root . '/1');
            self::assertSame('keep', file_get_contents($root . '/1'));
            self::assertFileDoesNotExist($root . '/valid');
        } finally {
            foreach (glob($root . '/*') as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }
    public function testInternalNotesAndTagsArePersistedAndOverwritten(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['name' => 'Ada'], null);
        self::assertNull($repository->find($id)['internal_notes']);

        $repository->updateInternalNotes($id, 'Call back', ['lead', 'ünïcode']);
        $row = $repository->find($id);
        self::assertSame('Call back', $row['internal_notes']);
        self::assertSame(['lead', 'ünïcode'], json_decode($row['internal_tags'], true));
        self::assertStringContainsString('ünïcode', $row['internal_tags'], 'Unicode must not be escaped.');

        $repository->updateInternalNotes($id, '', []);
        self::assertSame('', $repository->find($id)['internal_notes']);
        self::assertSame([], json_decode($repository->find($id)['internal_tags'], true));
    }

    public function testNotesDoNotLeakIntoPayloadAndOtherSubmissionsAreUntouched(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $first = $repository->create('contact', ['name' => 'Ada'], null);
        $second = $repository->create('contact', ['name' => 'Bob'], null);

        $repository->updateInternalNotes($first, 'secret note', ['vip']);

        self::assertSame(['name' => 'Ada'], json_decode($repository->find($first)['payload'], true));
        self::assertNull($repository->find($second)['internal_notes']);
        self::assertNull($repository->find($second)['internal_tags']);
    }

    public function testSearchFindsSubmissionsByNotesAndTags(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $first = $repository->create('contact', ['name' => 'Ada'], null);
        $repository->create('contact', ['name' => 'Bob'], null);
        $repository->updateInternalNotes($first, 'Needs follow-up next week', ['priority']);

        self::assertSame(1, $repository->count(null, null, 'follow-up'));
        self::assertSame(1, $repository->count(null, null, 'priority'));
        self::assertSame(1, $repository->count(null, null, 'Ada'));
        self::assertSame(0, $repository->count(null, null, 'nothing-matches'));
    }

    public function testSearchTreatsLikeWildcardsAsLiteralText(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $percent = $repository->create('contact', ['message' => '50% discount'], null);
        $repository->create('contact', ['message' => '505 discount'], null);
        $underscore = $repository->create('contact', ['message' => 'a_b'], null);
        $repository->create('contact', ['message' => 'axb'], null);
        $noted = $repository->create('contact', ['message' => 'plain'], null);
        $repository->updateInternalNotes($noted, '100% done', ['a_b-tag']);
        $repository->updateInternalNotes($repository->create('contact', ['message' => 'other'], null), '1000 done', ['axb-tag']);

        self::assertSame(1, $repository->count(null, null, '50%'));
        self::assertSame([$percent], array_map(static fn (array $row): int => (int) $row['id'], $repository->findPaginated(null, null, 1, 20, '50% d')));
        self::assertSame(2, $repository->count(null, null, 'a_b'));
        self::assertContains($underscore, array_map(static fn (array $row): int => (int) $row['id'], $repository->findPaginated(null, null, 1, 20, 'a_b')));
        self::assertSame(1, $repository->count(null, null, '100%'));
        self::assertSame(0, $repository->count(null, null, '\\'));
    }

    public function testNotesColumnsAreAddedToLegacyDatabases(): void
    {
        $path = sys_get_temp_dir() . '/formflow-legacy-' . bin2hex(random_bytes(6)) . '.sqlite';
        $legacy = new PDO('sqlite:' . $path);
        $legacy->exec('CREATE TABLE submissions (id INTEGER PRIMARY KEY AUTOINCREMENT, form_id TEXT NOT NULL, payload TEXT NOT NULL, ip_hash TEXT, status TEXT NOT NULL, created_at TEXT NOT NULL, sent_at TEXT, error_message TEXT)');
        $legacy->exec("INSERT INTO submissions (form_id, payload, status, created_at) VALUES ('contact', '{\"name\":\"Old\"}', 'sent', '2026-01-01T00:00:00+00:00')");
        unset($legacy);

        try {
            $repository = new SqliteSubmissionRepository($path);
            self::assertNull($repository->find(1)['internal_notes']);
            $repository->updateInternalNotes(1, 'migrated', ['legacy']);
            self::assertSame('migrated', $repository->find(1)['internal_notes']);
            self::assertSame(1, $repository->count(null, null, 'legacy'));
        } finally {
            unset($repository);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                is_file($file) && unlink($file);
            }
        }
    }

    public function testNotesAndTagsAreIndexedAndKeptInSyncWithUpdatesAndDeletes(): void
    {
        $path = sys_get_temp_dir() . '/formflow-index-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $repository = new SqliteSubmissionRepository($path);
            $inspect = new PDO('sqlite:' . $path);
            $hits = static fn (string $term): int => (int) $inspect->query("SELECT COUNT(*) FROM submissions_search WHERE submissions_search MATCH '\"" . $term . "\"'")->fetchColumn();

            $id = $repository->create('contact', ['name' => 'Ada'], null);
            self::assertSame(0, $hits('followup'));
            $repository->updateInternalNotes($id, 'needs followup soon', ['vip-customer']);
            self::assertSame(1, $hits('followup'));
            self::assertSame(1, $hits('vip-customer'));

            $repository->updateInternalNotes($id, 'resolved', []);
            self::assertSame(0, $hits('followup'));
            self::assertSame(0, $hits('vip-customer'));
            self::assertSame(1, $hits('resolved'));
            self::assertSame(1, $repository->count(null, null, 'resolved'));

            $repository->delete($id);
            self::assertSame(0, $hits('resolved'));
            self::assertSame(0, (int) $inspect->query('SELECT COUNT(*) FROM submissions_search')->fetchColumn());
        } finally {
            unset($repository, $inspect);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                is_file($file) && unlink($file);
            }
        }
    }

    public function testExistingIndexAndTriggersAreRebuiltWithNotesAndTagsExactlyOnce(): void
    {
        $path = sys_get_temp_dir() . '/formflow-reindex-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $repository = new SqliteSubmissionRepository($path);
            $first = $repository->create('contact', ['name' => 'Ada'], null);
            $second = $repository->create('contact', ['name' => 'Bob'], null);
            $repository->updateInternalNotes($first, 'legacy-note text', ['legacy-tag']);
            unset($repository);

            // Reproduce a database created before notes were indexed (and before schema versioning).
            $old = new PDO('sqlite:' . $path);
            $old->exec('PRAGMA user_version = 0');
            $old->exec('DROP TRIGGER submissions_search_ai');
            $old->exec('DROP TRIGGER submissions_search_au');
            $old->exec('DROP TRIGGER submissions_search_ad');
            $old->exec('DROP TABLE submissions_search');
            $old->exec("CREATE VIRTUAL TABLE submissions_search USING fts5(x, tokenize = 'trigram')");
            $old->exec("INSERT INTO submissions_search (rowid, x) SELECT id, form_id || ' ' || status || ' ' || COALESCE(error_message, '') || ' ' || payload FROM submissions");
            $old->exec("CREATE TRIGGER submissions_search_ai AFTER INSERT ON submissions BEGIN INSERT INTO submissions_search (rowid, x) VALUES (new.id, new.form_id || ' ' || new.status || ' ' || COALESCE(new.error_message, '') || ' ' || new.payload); END");
            $old->exec("CREATE TRIGGER submissions_search_au AFTER UPDATE ON submissions BEGIN DELETE FROM submissions_search WHERE rowid = old.id; INSERT INTO submissions_search (rowid, x) VALUES (new.id, new.form_id || ' ' || new.status || ' ' || COALESCE(new.error_message, '') || ' ' || new.payload); END");
            $old->exec('CREATE TRIGGER submissions_search_ad AFTER DELETE ON submissions BEGIN DELETE FROM submissions_search WHERE rowid = old.id; END');
            self::assertSame(0, (int) $old->query("SELECT COUNT(*) FROM submissions_search WHERE submissions_search MATCH '\"legacy-note\"'")->fetchColumn());

            $repository = new SqliteSubmissionRepository($path);
            new SqliteSubmissionRepository($path); // second initialization is a no-op

            self::assertSame(1, (int) $old->query("SELECT COUNT(*) FROM submissions_search WHERE submissions_search MATCH '\"legacy-note\"'")->fetchColumn());
            self::assertSame(1, (int) $old->query("SELECT COUNT(*) FROM submissions_search WHERE submissions_search MATCH '\"legacy-tag\"'")->fetchColumn());
            self::assertSame(2, (int) $old->query('SELECT COUNT(*) FROM submissions_search')->fetchColumn());
            self::assertSame(3, (int) $old->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'submissions_search_%'")->fetchColumn());
            self::assertSame(1, $repository->count(null, null, 'legacy-note'));
            $repository->updateInternalNotes($second, 'fresh-note', []);
            self::assertSame(1, (int) $old->query("SELECT COUNT(*) FROM submissions_search WHERE submissions_search MATCH '\"fresh-note\"'")->fetchColumn());
        } finally {
            unset($repository, $old);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                is_file($file) && unlink($file);
            }
        }
    }

    public function testSchemaVersionIsStampedAndGatesTheSearchIndexMigration(): void
    {
        $path = sys_get_temp_dir() . '/formflow-version-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $repository = new SqliteSubmissionRepository($path);
            $inspect = new PDO('sqlite:' . $path);
            self::assertSame(1, (int) $inspect->query('PRAGMA user_version')->fetchColumn());

            // The recorded version is authoritative: an up-to-date version is never
            // second-guessed by reading trigger SQL, so nothing is rebuilt.
            foreach (['ai', 'au', 'ad'] as $suffix) {
                $inspect->exec('DROP TRIGGER submissions_search_' . $suffix);
            }
            $inspect->exec('DROP TABLE submissions_search');
            new SqliteSubmissionRepository($path);
            self::assertSame(0, (int) $inspect->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'submissions_search'")->fetchColumn());

            // A database from before versioning (user_version 0) is migrated and stamped once.
            $inspect->exec('PRAGMA user_version = 0');
            $inspect->exec("INSERT INTO submissions (form_id, payload, status, created_at) VALUES ('contact', '{}', 'received', '2026-10-01T00:00:00+00:00')");
            new SqliteSubmissionRepository($path);
            self::assertSame(1, (int) $inspect->query('PRAGMA user_version')->fetchColumn());
            self::assertSame(1, (int) $inspect->query('SELECT COUNT(*) FROM submissions_search')->fetchColumn());
        } finally {
            unset($repository, $inspect);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                is_file($file) && unlink($file);
            }
        }
    }

    public function testNewerSchemaVersionIsLeftUntouched(): void
    {
        $path = sys_get_temp_dir() . '/formflow-newer-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            new SqliteSubmissionRepository($path);
            $inspect = new PDO('sqlite:' . $path);
            $inspect->exec('PRAGMA user_version = 7');
            new SqliteSubmissionRepository($path);
            self::assertSame(7, (int) $inspect->query('PRAGMA user_version')->fetchColumn());
        } finally {
            unset($inspect);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                is_file($file) && unlink($file);
            }
        }
    }

    public function testShortAndEscapedSearchTermsStillMatchNotesAndTags(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['message' => 'plain'], null);
        $repository->updateInternalNotes($id, 'ok 100% a_b back\\slash', ['x1']);
        $repository->create('contact', ['message' => 'other'], null);

        foreach (['ok', 'x1', '100%', 'a_b', 'back\\slash', '0% a'] as $term) {
            self::assertSame(1, $repository->count(null, null, $term), $term);
        }
        foreach (['10_%', 'a%b', 'o_ 1', '%%'] as $term) {
            self::assertSame(0, $repository->count(null, null, $term), $term);
        }
    }
}
