<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminSettingsService;
use PHPUnit\Framework\TestCase;

final class AdminSettingsServiceTest extends TestCase
{
    public function testEnvUpdatePreservesSymlinkAndWritesPersistentTarget(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-settings-link-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $target = $directory . '/runtime.env';
        file_put_contents($target, "APP_URL='https://old.example.com'\n");
        symlink('runtime.env', $directory . '/.env');

        try {
            $service = new AdminSettingsService([], $directory . '/.env');
            $service->writeEnvFile(['APP_URL' => 'https://new.example.com']);

            $this->assertTrue(is_link($directory . '/.env'));
            $this->assertSame("APP_URL='https://new.example.com'\n", file_get_contents($target));
        } finally {
            unlink($directory . '/.env');
            unlink($target);
            rmdir($directory);
        }
    }

    public function testHealthSettingsDefaultToEnabledWithEverySection(): void
    {
        $service = new AdminSettingsService([], null);
        $input = $service->currentSettings();

        self::assertSame('1', $input['health_enabled']);
        self::assertSame(['database', 'mail_queue', 'webhook_queue', 'backup'], $input['health_sections']);
    }

    public function testHealthSettingsAreValidatedAndStoredInEnv(): void
    {
        $service = new AdminSettingsService([], null);
        $base = $service->currentSettings() + ['ip_hash_secret' => str_repeat('a', 16), 'admin_username' => 'admin'];
        $base['ip_hash_secret'] = str_repeat('a', 16);

        $env = $service->settingsFromInput(['health_enabled' => '0', 'health_sections' => ['', 'backup', 'bogus', 'database', 'backup']] + $base)['env'];
        self::assertSame('0', $env['HEALTH_ENABLED']);
        self::assertSame('database,backup', $env['HEALTH_SECTIONS']);

        $env = $service->settingsFromInput(['health_enabled' => '1', 'health_sections' => ['']] + $base)['env'];
        self::assertSame('1', $env['HEALTH_ENABLED']);
        self::assertSame('', $env['HEALTH_SECTIONS']);
    }
}
