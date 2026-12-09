<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportCron;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportCronTest extends TestCase
{
    public static function schedules(): iterable
    {
        yield ['*/15 * * * *', '2026-12-09T12:00:00Z', '2026-12-09T12:15:00Z'];
        yield ['0 */3 * * *', '2026-12-09T12:01:00Z', '2026-12-09T15:00:00Z'];
        yield ['0 0 29 2 *', '2026-12-09T12:00:00Z', '2028-02-29T00:00:00Z'];
        yield ['0 0 29 2 *', '2099-12-09T12:00:00Z', '2104-02-29T00:00:00Z'];
        yield ['0 0 * * 7', '2026-12-09T12:00:00Z', '2026-12-13T00:00:00Z'];
        yield ['0 0 13 * 1', '2026-12-09T12:00:00Z', '2026-12-13T00:00:00Z'];
        yield ['0,30 9-17/2 * * 1-5', '2026-12-09T10:01:00Z', '2026-12-09T11:00:00Z'];
    }

    #[DataProvider('schedules')]
    public function testNextUtcOccurrence(string $cron, string $after, string $expected): void
    {
        self::assertSame(strtotime($expected), ExportCron::next($cron, strtotime($after)));
    }

    public static function invalidSchedules(): iterable
    {
        foreach (['* * * *', '60 * * * *', '*/0 * * * *', '0 0 30 2 *', '0 0 * * MON', '0 0 * * 8', '0 0 5-2 * *'] as $cron) {
            yield [$cron];
        }
    }

    #[DataProvider('invalidSchedules')]
    public function testRejectsInvalidOrImpossibleCron(string $cron): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportCron::next($cron, strtotime('2026-12-09T00:00:00Z'));
    }
}
