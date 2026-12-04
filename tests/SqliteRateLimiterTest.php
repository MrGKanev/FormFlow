<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SqliteRateLimiter;
use PHPUnit\Framework\TestCase;

final class SqliteRateLimiterTest extends TestCase
{
    public function testRejectedFloodDoesNotFillTheRateLimitTable(): void
    {
        $limiter = new SqliteRateLimiter(':memory:');
        self::assertNull($limiter->consume('contact', 'ip', 10, 1, 2));
        for ($i = 0; $i < 300; $i++) {
            self::assertSame('ip', $limiter->consume('contact', 'ip', 10, 1, 2));
        }
        self::assertSame(1, $limiter->countRecentHitsForForm('contact', 1440));
        self::assertNull($limiter->consume('contact', 'another-ip', 10, 1, 2));
        for ($i = 0; $i < 300; $i++) {
            self::assertSame('daily', $limiter->consume('contact', 'new-ip-' . $i, 10, 1, 2));
        }
        self::assertSame(2, $limiter->countRecentHitsForForm('contact', 1440));
    }

    public function testBlockedLogBudgetIsBoundedPerFormAndResetsOnANewUtcDay(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'formflow-rate-');
        self::assertNotFalse($database);

        try {
            $limiter = new SqliteRateLimiter($database);
            $otherConnection = new SqliteRateLimiter($database);
            for ($i = 0; $i < 200; $i++) {
                self::assertTrue(($i % 2 === 0 ? $limiter : $otherConnection)->reserveBlockedLog('contact'));
            }
            self::assertFalse($limiter->reserveBlockedLog('contact'));
            self::assertFalse($otherConnection->reserveBlockedLog('contact'));
            self::assertTrue($limiter->reserveBlockedLog('support'));
            self::assertSame(0, $limiter->countRecentHitsForForm('contact', 1440));

            $pdo = new \PDO('sqlite:' . $database);
            $pdo->exec("UPDATE blocked_log_budget SET day = '2000-01-01' WHERE form_id = 'contact'");
            self::assertTrue($otherConnection->reserveBlockedLog('contact'));
            self::assertSame(1, (int) $pdo->query("SELECT used FROM blocked_log_budget WHERE form_id = 'contact'")->fetchColumn());
        } finally {
            unset($pdo, $limiter, $otherConnection);
            foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
                if (is_file($file)) { unlink($file); }
            }
        }
    }

    public function testCountRecentHitsByIpCountsOnlyMatchingFormAndIp(): void
    {
        $limiter = new SqliteRateLimiter(':memory:');

        $limiter->hit('contact', 'ip-a');
        $limiter->hit('contact', 'ip-a');
        $limiter->hit('contact', 'ip-b');
        $limiter->hit('support', 'ip-a');

        $count = $limiter->countRecentHitsByIp('contact', 'ip-a', 10);

        $this->assertSame(2, $count);
    }

    public function testCountRecentHitsByIpTreatsNullIpHashSeparately(): void
    {
        $limiter = new SqliteRateLimiter(':memory:');

        $limiter->hit('contact', null);
        $limiter->hit('contact', 'ip-a');

        $count = $limiter->countRecentHitsByIp('contact', null, 10);

        $this->assertSame(1, $count);
    }

    public function testCountRecentHitsForFormCountsAcrossAllIps(): void
    {
        $limiter = new SqliteRateLimiter(':memory:');

        $limiter->hit('contact', 'ip-a');
        $limiter->hit('contact', 'ip-b');
        $limiter->hit('contact', 'ip-c');
        $limiter->hit('support', 'ip-a');

        $count = $limiter->countRecentHitsForForm('contact', 1440);

        $this->assertSame(3, $count);
    }

    public function testHitsForOneFormDoNotAffectAnotherForm(): void
    {
        $limiter = new SqliteRateLimiter(':memory:');

        $limiter->hit('contact', 'ip-a');

        $this->assertSame(0, $limiter->countRecentHitsByIp('support', 'ip-a', 10));
        $this->assertSame(0, $limiter->countRecentHitsForForm('support', 10));
    }
}
