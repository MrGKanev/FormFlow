<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminSettingsService;
use formflow\FormConfigRepositoryInterface;
use formflow\SqliteFormRepository;

final class AdminConfigBackupTest extends AdminTestCase
{
    public function testConfigExportAndBackupRejectMissingCsrfToken(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [];
            $this->assertSame(403, $controller->handle('admin/config/export')['status']);
            $this->assertSame(403, $controller->handle('admin/backup')['status']);

            $_POST = ['csrf_token' => 'wrong-token'];
            $this->assertSame(403, $controller->handle('admin/config/export')['status']);
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testBackupRejectsDatabasePathOutsideStorage(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "DATABASE_PATH='/etc/passwd'" . PHP_EOL, FILE_APPEND);

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken()];

            $this->assertSame(403, $controller->handle('admin/backup')['status']);
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testBackupRejectsNonSqliteFileInStorage(): void
    {
        $filename = 'not-sqlite-' . bin2hex(random_bytes(6)) . '.sqlite';
        $path = dirname(__DIR__, 2) . '/storage/' . $filename;
        file_put_contents($path, 'not a sqlite database');
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "DATABASE_PATH='storage/" . $filename . "'" . PHP_EOL, FILE_APPEND);

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken()];

            $this->assertSame(422, $controller->handle('admin/backup')['status']);
        } finally {
            $_POST = [];
            if (is_file($path)) {
                unlink($path);
            }
            $this->removeSettingsFiles($files);
        }
    }

    public function testConfigExportReturnsJson(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken()];
            $result = $controller->handle('admin/config/export');

            $this->assertSame(200, $result['status']);
            $this->assertSame('application/json; charset=utf-8', $result['headers']['Content-Type']);
            $this->assertIsArray(json_decode($result['body'], true));
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testConfigExportContainsNoCredentials(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                forms: ['contact' => ['recipient' => 'hello@example.com', 'notification_overrides' => ['slack_webhook_url' => 'https://hooks.example.com/TOPSECRET']]],
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken()];
            $body = $controller->handle('admin/config/export')['body'];
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            foreach (['turnstile-secret', 'TOPSECRET', '1234567890123456', 'ADMIN_PASSWORD_HASH', '$2y$'] as $leak) {
                $this->assertStringNotContainsString($leak, $body);
            }
            foreach (['smtp_password', 'turnstile_secret', 'ip_hash_secret', 'admin_totp_secret', 'recovery_token_hash', 'telegram_bot_token', 'mailer_dsn'] as $key) {
                $this->assertArrayNotHasKey($key, $data['settings']);
            }
            $this->assertSame('smtp.example.com', $data['settings']['smtp_host']);
            $this->assertArrayNotHasKey('notification_overrides', $data['forms']['contact']);
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testExportedConfigCanBeImportedWithoutLosingStoredSecrets(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $this->login($controller);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken()];
            $exported = $controller->handle('admin/config/export')['body'];

            $_POST = ['csrf_token' => $this->csrfToken(), 'config_json' => $exported];
            $result = $controller->handle('admin/config/import');

            $this->assertContains($result['status'], [200, 302], (string) ($result['body'] ?? ''));
            $env = (string) file_get_contents($files['env']);
            $this->assertStringContainsString('turnstile-secret', $env);
            $this->assertStringContainsString('1234567890123456', $env);
            $this->assertStringContainsString('pass', $env);
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testConfigImportDoesNotWriteSettingsWhenFormValidationFails(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'csrf_token' => $this->csrfToken(),
                'config_json' => json_encode([
                    'settings' => [
                        'app_url' => 'https://changed.example.com',
                    ],
                    'forms' => [
                        'bad_form' => [
                            'recipient' => 'not-an-email',
                            'allowed_origins' => ['https://example.com'],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
            ];

            $result = $controller->handle('admin/config/import');

            $this->assertSame(422, $result['status']);
            $this->assertStringContainsString("APP_URL='https://forms.example.com'", (string) file_get_contents($files['env']));
            $this->assertStringNotContainsString('changed.example.com', (string) file_get_contents($files['env']));
        } finally {
            $_POST = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testConfigImportRestoresSettingsAfterRepositoryWriteFailure(): void
    {
        $this->assertConfigImportRollsBackAfterWrite(1);
    }

    public function testConfigImportRollsBackEarlierFormWhenLaterWriteFails(): void
    {
        $this->assertConfigImportRollsBackAfterWrite(2);
    }

    private function assertConfigImportRollsBackAfterWrite(int $failAt): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['security'], "<?php return ['blocked_ips' => ['203.0.113.5'], 'trusted_proxies' => ['198.51.100.10']];\n");
        $settings = new AdminSettingsService(['203.0.113.10'], $files['env'], $files['admin'], $files['security']);
        $beforeSettings = $settings->currentSettings();
        $beforeSecurity = $settings->securityFromConfig(require $files['security']);
        $stored = new SqliteFormRepository(':memory:');
        $stored->create('contact', ['recipient' => 'original@example.com']);
        $beforeForms = $stored->all();
        $repository = $this->createStub(FormConfigRepositoryInterface::class);
        $repository->method('all')->willReturnCallback($stored->all(...));
        $repository->method('delete')->willReturnCallback($stored->delete(...));
        $updates = 0;
        $observed = null;
        $repository->method('update')->willReturnCallback(static function (string $id, array $config) use ($stored, $settings, $files, $failAt, &$updates, &$observed): void {
            $stored->update($id, $config);
            if (++$updates === $failAt) {
                $observed = [$settings->currentSettings()['app_url'], require $files['security'], $stored->all()];
                throw new \RuntimeException('Injected repository write failure');
            }
        });
        try {
            $controller = $this->makeController(formRepository: $repository, envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $this->login($controller);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['csrf_token' => $this->csrfToken(), 'config_json' => json_encode([
                'settings' => ['app_url' => 'https://changed.example.com'],
                'security' => ['blocked_ips' => ['198.51.100.5']],
                'forms' => ['contact' => ['recipient' => 'changed@example.com'], 'support' => ['recipient' => 'support@example.com']],
            ], JSON_THROW_ON_ERROR)];
            $response = $controller->handle('admin/config/import');
            self::assertSame(422, $response['status']);
            self::assertStringContainsString('rolled back', $response['body']);
            self::assertNotNull($observed);
            self::assertSame('https://changed.example.com', $observed[0]);
            self::assertSame(['198.51.100.5'], $observed[1]['blocked_ips']);
            self::assertSame('changed@example.com', $observed[2]['contact']['recipient']);
            self::assertCount($failAt, $observed[2]);
            self::assertSame($beforeSettings, $settings->currentSettings());
            self::assertSame($beforeSecurity, $settings->securityFromConfig(require $files['security']));
            self::assertSame($beforeForms, $stored->all());
        } finally {
            $this->removeSettingsFiles($files);
        }
    }
}
