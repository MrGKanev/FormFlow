<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\SettingsSnapshot;
use PHPUnit\Framework\TestCase;

final class SettingsSnapshotTest extends TestCase
{
    public function testStringAndIntFallBackForMissingOrNonScalarValues(): void
    {
        $snapshot = new SettingsSnapshot(['a' => 12, 'b' => ['x'], 'n' => '7', 'bad' => 'abc']);

        self::assertSame('12', $snapshot->string('a'));
        self::assertSame('fallback', $snapshot->string('b', 'fallback'));
        self::assertSame('', $snapshot->string('missing'));
        self::assertSame(7, $snapshot->int('n'));
        self::assertSame(3, $snapshot->int('bad', 3));
        self::assertSame(0, $snapshot->int('missing'));
        self::assertSame(['a' => 12, 'b' => ['x'], 'n' => '7', 'bad' => 'abc'], $snapshot->toArray());
    }

    public function testLinesAreTrimmedDeduplicatedAndSkipBlanks(): void
    {
        $snapshot = new SettingsSnapshot(['ips' => "1.1.1.1\r\n  \n2.2.2.2 \n1.1.1.1\n"]);

        self::assertSame(['1.1.1.1', '2.2.2.2'], $snapshot->lines('ips'));
        self::assertSame([], $snapshot->lines('missing'));
    }

    public function testDefaultsAndFixedWebhookMode(): void
    {
        $empty = new SettingsSnapshot([]);
        self::assertSame('production', $empty->appEnv());
        self::assertSame('storage/submissions.sqlite', $empty->databasePath());
        self::assertSame('sync', $empty->mailDeliveryMode());
        self::assertSame('queue', (new SettingsSnapshot(['webhook_delivery_mode' => 'sync']))->webhookDeliveryMode());

        $configured = new SettingsSnapshot(['app_env' => 'local', 'database_path' => '/db', 'mail_delivery_mode' => 'queue']);
        self::assertSame(['local', '/db', 'queue'], [$configured->appEnv(), $configured->databasePath(), $configured->mailDeliveryMode()]);
    }
}
