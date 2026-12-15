<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\HealthReport;
use formflow\SqliteSubmissionRepository;
use formflow\SqliteWebhookDeliveryRepository;
use PHPUnit\Framework\TestCase;

final class HealthReportTest extends TestCase
{
    use MonitoringFixture;

    public function testMissingDatabaseIsNotInitializedButStillHealthyAndIsNotCreated(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';

        $report = HealthReport::collect($database, $this->root, 1000);

        self::assertTrue($report['healthy']);
        self::assertSame('not_initialized', $report['body']['database']['status']);
        self::assertSame('ok', $report['body']['status']);
        self::assertSame('formflow', $report['body']['service']);
        self::assertFileDoesNotExist($database);
        self::assertArrayNotHasKey('mail_queue', $report['body']);
    }

    public function testReportsQueueDepthAndAgeOfOldestUndeliveredItem(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';
        $repository = new SqliteSubmissionRepository($database);
        new SqliteWebhookDeliveryRepository($database);
        $repository->create('contact', ['email' => 'private@example.com'], null, 'pending_mail');
        $repository->create('contact', ['email' => 'private@example.com'], null, 'pending_mail');
        $repository->create('contact', ['email' => 'private@example.com'], null, 'failed');
        $repository->create('contact', ['email' => 'private@example.com'], null, 'sent');
        $now = time() + 120;

        $report = HealthReport::collect($database, $this->root, $now);

        self::assertTrue($report['healthy']);
        self::assertSame('ok', $report['body']['database']['status']);
        self::assertSame(2, $report['body']['mail_queue']['pending']);
        self::assertSame(1, $report['body']['mail_queue']['failed']);
        self::assertEqualsWithDelta(120, $report['body']['mail_queue']['oldest_pending_age_seconds'], 5);
        self::assertSame(0, $report['body']['webhook_queue']['pending']);
        self::assertNull($report['body']['webhook_queue']['oldest_pending_age_seconds']);
        self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testEmptyQueuesHaveNoOldestAge(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';
        new SqliteSubmissionRepository($database);

        $report = HealthReport::collect($database, $this->root, time());

        self::assertSame(0, $report['body']['mail_queue']['pending']);
        self::assertNull($report['body']['mail_queue']['oldest_pending_age_seconds']);
    }

    public function testCorruptDatabaseIsUnavailableAndUnhealthyWithoutLeakingDetails(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';
        file_put_contents($database, str_repeat('not a database ', 100));

        $report = HealthReport::collect($database, $this->root, time());

        self::assertFalse($report['healthy']);
        self::assertSame('unavailable', $report['body']['database']['status']);
        self::assertSame('degraded', $report['body']['status']);
        self::assertStringNotContainsString($this->root, json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testLastBackupResultComesFromVerificationAndHeartbeatWithoutPathsOrErrors(): void
    {
        $this->heartbeat('backup', ['status' => 'completed', 'last_run' => '2026-12-01T00:00:00+00:00', 'last_success' => '2026-12-01T00:00:00+00:00']);
        file_put_contents($this->root . '/storage/runtime/backup-verification.json', json_encode([
            'ok' => false, 'checked_at' => '2026-12-02T00:00:00+00:00', 'archive' => 'formflow-secret.tar',
            'integrity' => 'ok', 'tables' => [], 'error' => '/var/www/private/path failed',
        ], JSON_THROW_ON_ERROR));

        $report = HealthReport::collect($this->root . '/storage/none.sqlite', $this->root, time());

        self::assertSame([
            'last_success_at' => '2026-12-01T00:00:00+00:00',
            'verification' => 'failed',
            'verified_at' => '2026-12-02T00:00:00+00:00',
        ], $report['body']['backup']);
        $encoded = json_encode($report, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret', $encoded);
        self::assertStringNotContainsString('/var/www', $encoded);
    }

    public function testBackupSectionReportsUnknownWhenNeverRun(): void
    {
        $report = HealthReport::collect($this->root . '/storage/none.sqlite', $this->root, time());

        self::assertSame(['last_success_at' => null, 'verification' => 'unknown', 'verified_at' => null], $report['body']['backup']);
    }

    public function testOnlyTheSelectedSectionsAreReported(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';
        new SqliteSubmissionRepository($database);

        $all = HealthReport::collect($database, $this->root, 1000)['body'];
        self::assertArrayHasKey('mail_queue', $all);
        self::assertArrayHasKey('backup', $all);

        $some = HealthReport::collect($database, $this->root, 1000, ['mail_queue'])['body'];
        self::assertSame(['status', 'service', 'time', 'mail_queue'], array_keys($some));

        $none = HealthReport::collect($database, $this->root, 1000, [])['body'];
        self::assertSame(['status', 'service', 'time'], array_keys($none));
    }

    public function testHiddenDatabaseSectionStillTurnsStatusDegradedWhenDatabaseIsUnreadable(): void
    {
        $database = $this->root . '/storage/submissions.sqlite';
        file_put_contents($database, str_repeat('garbage ', 200));

        $report = HealthReport::collect($database, $this->root, 1000, []);

        self::assertFalse($report['healthy']);
        self::assertSame('degraded', $report['body']['status']);
        self::assertArrayNotHasKey('database', $report['body']);
    }
}
