<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\GeoIpDatabaseManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class GeoIpDatabaseManagerTest extends TestCase
{
    public function testValidatesAnActualMaxMindCityDatabase(): void
    {
        (new GeoIpDatabaseManager(sys_get_temp_dir()))->validate(__DIR__ . '/../Fixtures/GeoIP2-City-Test.mmdb');
        $this->addToAssertionCount(1);
    }

    public function testRejectsMalformedDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not a valid MaxMind database');
        (new GeoIpDatabaseManager(sys_get_temp_dir()))->validate(__FILE__);
    }

    public function testRejectsLocalPathThatWasNotUploaded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('successfully uploaded');
        (new GeoIpDatabaseManager(sys_get_temp_dir()))->importUploaded([
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => __DIR__ . '/../Fixtures/GeoIP2-City-Test.mmdb',
        ]);
    }
}
