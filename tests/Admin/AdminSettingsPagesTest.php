<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

final class AdminSettingsPagesTest extends AdminTestCase
{
    public function testSettingsPageRendersCurrentSettings(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $result = $controller->handle('admin/settings');

            $this->assertSame(200, $result['status']);
            $this->assertStringContainsString('Runtime configuration', $result['body']);
            $this->assertStringContainsString('https://forms.example.com', $result['body']);
            $this->assertStringContainsString('href="/admin/whitelist"', $result['body']);
            $this->assertStringContainsString('href="/admin/users"', $result['body']);
            $this->assertStringContainsString('href="/admin/audit"', $result['body']);
            $this->assertStringContainsString('href="/admin/settings?tab=delivery"', $result['body']);
            $this->assertStringContainsString('href="/admin/settings?tab=maintenance"', $result['body']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSettingsProtectionTabRendersOnlyProtectionFields(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);
            $_GET = ['tab' => 'protection'];

            $result = $controller->handle('admin/settings');

            $this->assertSame(200, $result['status']);
            $this->assertStringContainsString('Global blocklist', $result['body']);
            $this->assertStringContainsString('203.0.113.5', $result['body']);
            $this->assertStringNotContainsString('SMTP host', $result['body']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSettingsPostUpdatesEnvAdminAndSecurityFiles(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $controller->handle('admin/settings');
            $token = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'app_env' => 'local',
                'app_url' => 'https://forms.test',
                'mailer_dsn' => '',
                'smtp_host' => 'smtp.mail.test',
                'smtp_port' => '465',
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'new-user',
                'smtp_password' => 'new-pass',
                'mail_from' => 'new@example.com',
                'mail_from_name' => 'New Formflow',
                'turnstile_secret' => 'new-turnstile',
                'turnstile_site_key' => 'turnstile-site',
                'hcaptcha_secret' => 'hcaptcha-secret',
                'hcaptcha_site_key' => 'hcaptcha-site',
                'recaptcha_secret' => 'recaptcha-secret',
                'recaptcha_site_key' => 'recaptcha-site',
                'friendly_captcha_api_key' => 'friendly-api-key',
                'friendly_captcha_site_key' => 'friendly-site',
                'database_path' => 'storage/new.sqlite',
                'ip_hash_secret' => 'abcdef1234567890',
                'retention_days' => '90',
                'admin_username' => 'owner',
                'admin_password' => 'new-password',
                'login_rate_limit_max' => '9',
                'login_rate_limit_window' => '30',
                'blocked_ips' => "198.51.100.5\n198.51.100.0/24",
                'csrf_token' => $token,
            ];

            $result = $controller->handle('admin/settings');

            $this->assertSame(302, $result['status']);
            $this->assertSame('/admin/settings?tab=general&saved=1', $result['redirect']);

            $env = file_get_contents($files['env']);
            $this->assertStringContainsString("APP_ENV='local'", (string) $env);
            $this->assertStringContainsString("APP_URL='https://forms.test'", (string) $env);
            $this->assertStringContainsString("SMTP_HOST='smtp.mail.test'", (string) $env);
            $this->assertStringContainsString("SMTP_PORT='465'", (string) $env);
            $this->assertStringContainsString("SMTP_ENCRYPTION='ssl'", (string) $env);
            $this->assertStringContainsString("SMTP_USERNAME='new-user'", (string) $env);
            $this->assertStringContainsString("SMTP_PASSWORD='new-pass'", (string) $env);
            $this->assertStringContainsString("HCAPTCHA_SECRET='hcaptcha-secret'", (string) $env);
            $this->assertStringContainsString("RECAPTCHA_SITE_KEY='recaptcha-site'", (string) $env);
            $this->assertStringContainsString("FRIENDLY_CAPTCHA_API_KEY='friendly-api-key'", (string) $env);
            $this->assertStringContainsString("RETENTION_DAYS='90'", (string) $env);
            $this->assertStringContainsString("ADMIN_USERNAME='owner'", (string) $env);
            $this->assertMatchesRegularExpression("/ADMIN_PASSWORD_HASH='\\\$2y\\\$/", (string) $env);

            $adminConfig = require $files['admin'];
            $this->assertSame(['203.0.113.10'], $adminConfig['allowed_ips']);
            $this->assertSame(9, $adminConfig['login_rate_limit']['max']);
            $this->assertSame(30, $adminConfig['login_rate_limit']['window_minutes']);

            $securityConfig = require $files['security'];
            $this->assertSame(['198.51.100.5', '198.51.100.0/24'], $securityConfig['blocked_ips']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testPasswordChangeRotatesSessionIdAndEndsTheSession(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $this->login($controller);
            $controller->handle('admin/settings');
            $before = session_id();
            self::assertNotSame('', $before);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['admin_username' => 'admin', 'admin_password' => 'brand-new-password', 'csrf_token' => $this->csrfToken()];
            $controller->handle('admin/settings');

            self::assertNotSame($before, session_id());
            self::assertArrayNotHasKey('admin_logged_in', $_SESSION);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSavingSettingsWithoutPasswordChangeKeepsTheSessionId(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $this->login($controller);
            $controller->handle('admin/settings');
            $before = session_id();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['admin_username' => 'admin', 'admin_password' => '', 'csrf_token' => $this->csrfToken()];
            $result = $controller->handle('admin/settings');

            self::assertSame(302, $result['status']);
            self::assertSame($before, session_id());
            self::assertTrue($_SESSION['admin_logged_in'] ?? false);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSettingsTabSavePreservesValuesFromOtherTabs(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);
            $controller->handle('admin/settings');
            $token = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'action' => 'save',
                'tab' => 'delivery',
                'smtp_host' => 'smtp.changed.example',
                'csrf_token' => $token,
            ];

            $result = $controller->handle('admin/settings');

            $this->assertSame(302, $result['status']);
            $this->assertSame('/admin/settings?tab=delivery&saved=1', $result['redirect']);
            $env = (string) file_get_contents($files['env']);
            $this->assertStringContainsString("SMTP_HOST='smtp.changed.example'", $env);
            $this->assertStringContainsString("APP_URL='https://forms.example.com'", $env);
            $this->assertStringContainsString("IP_HASH_SECRET='1234567890123456'", $env);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testIntegrationsPageSavesNotificationSettings(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $page = $controller->handle('admin/integrations');
            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('Telegram', $page['body']);
            $this->assertStringContainsString('Generic webhook', $page['body']);
            $token = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'discord_webhook_url' => 'https://discord.com/api/webhooks/example',
                'slack_webhook_url' => 'https://hooks.slack.com/services/example',
                'generic_webhook_url' => 'https://hooks.example.com/formflow',
                'telegram_bot_token' => '123456:telegram-token',
                'telegram_chat_id' => '-1001234567890',
                'csrf_token' => $token,
            ];

            $result = $controller->handle('admin/integrations');

            $this->assertSame(302, $result['status']);
            $this->assertSame('/admin/integrations?saved=1', $result['redirect']);
            $env = (string) file_get_contents($files['env']);
            $this->assertStringContainsString("DISCORD_WEBHOOK_URL='https://discord.com/api/webhooks/example'", $env);
            $this->assertStringContainsString("GENERIC_WEBHOOK_URL='https://hooks.example.com/formflow'", $env);
            $this->assertStringContainsString("TELEGRAM_CHAT_ID='-1001234567890'", $env);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testGeoipImportRequiresLoginAndCsrfAndRejectsFakeUploads(): void
    {
        $controller = $this->makeController();
        $this->assertSame(302, $controller->handle('admin/integrations/geoip')['status']);
        $this->login($controller);

        $this->assertSame(405, $controller->handle('admin/integrations/geoip')['status']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => 'invalid'];
        $this->assertSame(419, $controller->handle('admin/integrations/geoip')['status']);

        $_POST = ['csrf_token' => $this->csrfToken()];
        $_FILES['geoip_database'] = ['error' => UPLOAD_ERR_OK, 'tmp_name' => __DIR__ . '/../Fixtures/GeoIP2-City-Test.mmdb'];
        try {
            $result = $controller->handle('admin/integrations/geoip');
            $this->assertSame(422, $result['status']);
            $this->assertStringContainsString('successfully uploaded', $result['body']);
        } finally {
            unset($_FILES['geoip_database']);
        }
    }

    public function testSettingsPostRejectsInvalidBlockedIp(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $controller->handle('admin/settings');
            $token = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'app_env' => 'production',
                'app_url' => 'https://forms.example.com',
                'mailer_dsn' => '',
                'smtp_host' => '',
                'smtp_port' => '587',
                'smtp_encryption' => 'tls',
                'smtp_username' => '',
                'smtp_password' => '',
                'mail_from' => '',
                'mail_from_name' => 'formflow',
                'turnstile_secret' => '',
                'database_path' => 'storage/submissions.sqlite',
                'ip_hash_secret' => '1234567890123456',
                'retention_days' => '180',
                'admin_username' => 'admin',
                'login_rate_limit_max' => '5',
                'login_rate_limit_window' => '15',
                'blocked_ips' => 'not-an-ip',
                'csrf_token' => $token,
            ];

            $result = $controller->handle('admin/settings');

            $this->assertSame(422, $result['status']);
            $securityConfig = require $files['security'];
            $this->assertSame(['203.0.113.5'], $securityConfig['blocked_ips']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSettingsTotpGenerationRendersQrCode(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $controller->handle('admin/settings');
            $token = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'action' => 'generate_totp',
                'csrf_token' => $token,
            ];

            $result = $controller->handle('admin/settings');

            $this->assertSame(200, $result['status']);
            $this->assertStringContainsString('class="qr-svg totp-qr"', $result['body']);
            $this->assertStringContainsString('otpauth://totp/FormFlow%3Aadmin', $result['body']);

            $env = file_get_contents($files['env']);
            $this->assertMatchesRegularExpression("/ADMIN_TOTP_SECRET='[A-Z2-7]+'/", (string) $env);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testSystemPageWarnsWhenDatabaseWasRecreatedDuringRequest(): void
    {
        $controller = $this->makeController(databaseExistedAtRequestStart: false);
        $this->login($controller);

        $result = $controller->handle('admin/system');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('Database file was missing during this admin session', $result['body']);
        $this->assertStringContainsString('Recreated during session', $result['body']);
    }
}
