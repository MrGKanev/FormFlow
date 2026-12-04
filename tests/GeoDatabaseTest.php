<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\GeoDatabase;
use PHPUnit\Framework\TestCase;

final class GeoDatabaseTest extends TestCase
{
    public function testSelectsValidUpdaterDatabaseAndIgnoresBrokenImport(): void
    {
        $root = sys_get_temp_dir() . '/formflow-geo-' . bin2hex(random_bytes(6));
        mkdir($root . '/storage/geoip', 0700, true);
        try {
            file_put_contents($root . '/storage/geoip/GeoLite2.mmdb', 'broken');
            copy(__DIR__ . '/Fixtures/GeoIP2-City-Test.mmdb', $root . '/storage/geoip/GeoLite2-City.mmdb');
            $database = GeoDatabase::latest($root);
            self::assertNotNull($database);
            self::assertSame('GeoIP2-City', $database['type']);
            self::assertStringEndsWith('/GeoLite2-City.mmdb', $database['path']);
            self::assertGreaterThan(0, $database['built_at']);
        } finally {
            foreach (glob($root . '/storage/geoip/*') ?: [] as $file) { unlink($file); }
            rmdir($root . '/storage/geoip');
            rmdir($root . '/storage');
            rmdir($root);
        }
    }
}
