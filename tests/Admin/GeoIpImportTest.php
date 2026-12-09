<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\GeoIpDatabaseManager;
use formflow\Admin\GeoIpUploadSpy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/GeoIpUploadSpy.php';

final class GeoIpImportTest extends TestCase
{
    private string $root;
    private string $source;
    private string $target;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/formflow-geo-import-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/storage/geoip', 0700, true);
        $this->source = $this->root . '/uploaded.mmdb';
        $this->target = $this->root . '/storage/geoip/GeoLite2.mmdb';
        copy(__DIR__ . '/../Fixtures/GeoIP2-City-Test.mmdb', $this->target);
        file_put_contents($this->source, file_get_contents($this->target) . "\n");
        GeoIpUploadSpy::$source = $this->source;
    }

    protected function tearDown(): void
    {
        GeoIpUploadSpy::$source = GeoIpUploadSpy::$fail = null;
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testSuccessfulUploadReplacesDatabasePrivatelyAndRemovesTemporaryFiles(): void
    {
        $expected = hash_file('sha256', $this->source);
        self::assertNotSame(hash_file('sha256', $this->target), $expected);
        (new GeoIpDatabaseManager($this->root))->importUploaded(['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->source]);
        self::assertSame($expected, hash_file('sha256', $this->target));
        self::assertSame(0640, fileperms($this->target) & 0777);
        self::assertFileDoesNotExist($this->source);
        self::assertSame([], glob(dirname($this->target) . '/.geoip-*'));
    }

    public static function failingStages(): iterable
    {
        yield ['move'];
        yield ['chmod'];
        yield ['rename'];
    }

    #[DataProvider('failingStages')]
    public function testFailedReplacementKeepsWorkingDatabaseAndCleansTemporaryFile(string $stage): void
    {
        $before = hash_file('sha256', $this->target);
        GeoIpUploadSpy::$fail = $stage;
        try {
            (new GeoIpDatabaseManager($this->root))->importUploaded(['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->source]);
            self::fail('Injected replacement failure must be surfaced.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unable to install the geolocation database.', $exception->getMessage());
        }
        self::assertSame($before, hash_file('sha256', $this->target));
        self::assertSame([], glob(dirname($this->target) . '/.geoip-*'));
    }

    public function testInvalidUploadCannotReplaceWorkingDatabase(): void
    {
        $before = hash_file('sha256', $this->target);
        file_put_contents($this->source, 'invalid database');
        try {
            (new GeoIpDatabaseManager($this->root))->importUploaded(['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->source]);
            self::fail('Invalid database must be rejected before replacement.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('not a valid MaxMind database', $exception->getMessage());
        }
        self::assertSame($before, hash_file('sha256', $this->target));
        self::assertFileExists($this->source);
        self::assertSame([], glob(dirname($this->target) . '/.geoip-*'));
    }
}
