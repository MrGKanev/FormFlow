<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminConfigTransferService;
use formflow\Admin\AdminSettingsService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AdminConfigTransferServiceTest extends TestCase
{
    private function service(): AdminConfigTransferService
    {
        return new AdminConfigTransferService(new AdminSettingsService(['203.0.113.10']));
    }

    public function testExportOmitsEveryCredentialButKeepsOrdinarySettings(): void
    {
        $secrets = [
            'mailer_dsn', 'smtp_password', 'turnstile_secret', 'hcaptcha_secret', 'recaptcha_secret',
            'friendly_captcha_api_key', 'discord_webhook_url', 'slack_webhook_url', 'generic_webhook_url',
            'telegram_bot_token', 'ip_hash_secret', 'admin_totp_secret', 'recovery_token_hash', 'recovery_token_expires_at',
        ];
        $settings = array_fill_keys($secrets, 'sensitive-value') + ['app_url' => 'https://forms.example.com', 'smtp_host' => 'smtp.example.com'];

        $export = $this->service()->exportData($settings, [
            'contact' => ['recipient' => 'a@example.com', 'notification_overrides' => ['slack_webhook_url' => 'https://hooks.example/secret']],
        ], ['blocked_ips' => ['203.0.113.9']]);

        self::assertSame(['app_url' => 'https://forms.example.com', 'smtp_host' => 'smtp.example.com'], $export['settings']);
        self::assertSame(['contact' => ['recipient' => 'a@example.com']], $export['forms']);
        self::assertSame(['blocked_ips' => ['203.0.113.9']], $export['security']);
        self::assertStringNotContainsString('sensitive-value', json_encode($export, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('hooks.example', json_encode($export, JSON_THROW_ON_ERROR));
    }

    public function testImportWithoutSectionsWritesNothing(): void
    {
        self::assertSame(['settings' => null, 'security' => null, 'forms' => []], $this->service()->prepareImport([], [], []));
    }

    public function testImportNormalizesForms(): void
    {
        $prepared = $this->service()->prepareImport(['forms' => ['contact' => ['recipient' => 'a@example.com', 'subject' => 'Hi']]], [], []);

        self::assertSame(['contact'], array_keys($prepared['forms']));
        self::assertSame('a@example.com', $prepared['forms']['contact']['recipient']);
    }

    public function testImportRejectsNonStringFormIdsAndNonArrayConfigs(): void
    {
        foreach ([[['recipient' => 'a@example.com']], ['contact' => 'not-an-array']] as $forms) {
            try {
                $this->service()->prepareImport(['forms' => $forms], [], []);
                self::fail('Malformed forms must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Imported forms must be keyed by valid form IDs.', $exception->getMessage());
            }
        }
    }

    public function testImportRejectsInvalidFormConfigurationBeforeAnythingIsPrepared(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->prepareImport(['forms' => ['contact' => ['recipient' => 'not-an-email']]], [], []);
    }

    public function testImportedSettingsKeepCurrentSecretsWhenTheyAreAbsent(): void
    {
        $current = ['app_env' => 'production', 'admin_username' => 'admin', 'smtp_password' => 'keep-me', 'ip_hash_secret' => str_repeat('s', 32), 'retention_days' => '180', 'database_path' => 'storage/submissions.sqlite', 'mail_delivery_mode' => 'sync'];
        $prepared = $this->service()->prepareImport(['settings' => ['retention_days' => '30']], $current, []);

        self::assertIsArray($prepared['settings']);
        self::assertSame('30', $prepared['settings']['env']['RETENTION_DAYS']);
        self::assertSame('keep-me', $prepared['settings']['env']['SMTP_PASSWORD']);
        self::assertSame(str_repeat('s', 32), $prepared['settings']['env']['IP_HASH_SECRET']);
    }
}
