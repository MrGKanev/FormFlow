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

    public function testFindForExportAppliesSearchAndStatusFilters(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['email' => 'ada@example.com'], null, 'received');
        $repository->create('contact', ['email' => 'ada@example.com'], null, 'failed');
        $repository->create('support', ['email' => 'ada@example.com'], null, 'received');

        $rows = $repository->findForExport('contact', 'received', 'ada@example.com');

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
}
