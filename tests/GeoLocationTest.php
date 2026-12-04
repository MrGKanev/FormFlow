<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\GeoLocation;
use PHPUnit\Framework\TestCase;

final class GeoLocationTest extends TestCase
{
    public function testLookupUsesLocalDatabaseAndHandlesMissingAddresses(): void
    {
        $geo = new GeoLocation(__DIR__ . '/Fixtures/GeoIP2-City-Test.mmdb');
        self::assertSame(['country' => 'United Kingdom', 'city' => 'London'], $geo->lookup('81.2.69.160'));
        self::assertNull($geo->lookup('127.0.0.1'));
        self::assertNull($geo->lookup(null));
        self::assertNull($geo->lookup('not-an-ip'));
    }

    public function testMissingOrCorruptDatabaseDoesNotPreventSubmission(): void
    {
        self::assertNull((new GeoLocation(__DIR__ . '/missing.mmdb'))->lookup('81.2.69.160'));
        $oldLog = ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            self::assertNull((new GeoLocation(__FILE__))->lookup('81.2.69.160'));
        } finally {
            ini_set('error_log', (string) $oldLog);
        }
    }
}
