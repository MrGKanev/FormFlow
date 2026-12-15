<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminController;
use formflow\AdminAuth;
use formflow\AdminIpWhitelist;
use formflow\AdminUserRepositoryInterface;
use formflow\AuditLogRepositoryInterface;
use formflow\FormApiKeyRepositoryInterface;
use formflow\FormConfigRepositoryInterface;
use formflow\MailSenderInterface;
use formflow\SqliteAdminWhitelistRepository;
use formflow\SqliteFormApiKeyRepository;
use formflow\SqliteFormRepository;
use formflow\SqliteRateLimiter;
use formflow\SqliteSubmissionRepository;
use formflow\SqliteWebhookDeliveryRepository;
use PHPUnit\Framework\TestCase;

abstract class AdminTestCase extends TestCase
{
    protected const PASSWORD = 'correct-password';

    protected function setUp(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $_SESSION = [];

        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REMOTE_ADDR']);
    }

    /**
     * @param list<string> $allowedIps
     * @param array<string, array<string, mixed>>|null $forms
     */
    protected function makeController(
        array $allowedIps = ['203.0.113.10'],
        ?SqliteSubmissionRepository $submissions = null,
        ?SqliteAdminWhitelistRepository $whitelistRepository = null,
        ?FormApiKeyRepositoryInterface $apiKeys = null,
        ?array $forms = null,
        ?FormConfigRepositoryInterface $formRepository = null,
        bool $devLoginEnabled = false,
        ?string $envPath = null,
        ?string $adminConfigPath = null,
        ?string $securityConfigPath = null,
        ?AdminUserRepositoryInterface $adminUsers = null,
        ?AuditLogRepositoryInterface $auditLog = null,
        ?MailSenderInterface $mailSender = null,
        ?SqliteWebhookDeliveryRepository $webhookDeliveries = null,
        string $uploadDirectory = '',
        ?string $root = null,
        bool $databaseExistedAtRequestStart = true
    ): AdminController {
        $whitelistRepository ??= new SqliteAdminWhitelistRepository(':memory:');
        $forms ??= [
            'contact' => ['recipient' => 'hello@example.com'],
            'support' => ['recipient' => 'support@example.com'],
        ];

        return new AdminController(
            new AdminAuth(
                'admin',
                password_hash(self::PASSWORD, PASSWORD_DEFAULT),
                new SqliteRateLimiter(':memory:'),
                5,
                15,
                $adminUsers
            ),
            new AdminIpWhitelist($allowedIps, $whitelistRepository),
            $submissions ?? new SqliteSubmissionRepository(':memory:'),
            $whitelistRepository,
            $allowedIps,
            'test-ip-hash-secret',
            $apiKeys ?? new SqliteFormApiKeyRepository(':memory:'),
            $forms,
            $formRepository ?? new SqliteFormRepository(':memory:'),
            $devLoginEnabled,
            $envPath,
            $adminConfigPath,
            $securityConfigPath,
            $adminUsers,
            $auditLog,
            $mailSender,
            $webhookDeliveries,
            null,
            $uploadDirectory,
            $root,
            null,
            $databaseExistedAtRequestStart
        );
    }

    /** @return array{dir: string, env: string, admin: string, security: string} */
    protected function settingsFiles(): array
    {
        $dir = sys_get_temp_dir() . '/formflow-admin-settings-' . bin2hex(random_bytes(6));
        mkdir($dir);

        $envPath = $dir . '/.env';
        $adminConfigPath = $dir . '/admin.php';
        $securityConfigPath = $dir . '/security.php';

        file_put_contents($envPath, implode(PHP_EOL, [
            "APP_ENV='production'",
            "APP_URL='https://forms.example.com'",
            "MAILER_DSN=''",
            "SMTP_HOST='smtp.example.com'",
            "SMTP_PORT='587'",
            "SMTP_ENCRYPTION='tls'",
            "SMTP_USERNAME='user'",
            "SMTP_PASSWORD='pass'",
            "MAIL_FROM='forms@example.com'",
            "MAIL_FROM_NAME='formflow'",
            "TURNSTILE_SECRET='turnstile-secret'",
            "DATABASE_PATH='storage/submissions.sqlite'",
            "IP_HASH_SECRET='1234567890123456'",
            "RETENTION_DAYS='180'",
            "ADMIN_USERNAME='admin'",
            "ADMIN_PASSWORD_HASH='" . password_hash(self::PASSWORD, PASSWORD_DEFAULT) . "'",
            '',
        ]));

        file_put_contents($adminConfigPath, "<?php\n\ndeclare(strict_types=1);\n\nreturn ['allowed_ips' => ['203.0.113.10'], 'login_rate_limit' => ['max' => 5, 'window_minutes' => 15]];\n");
        file_put_contents($securityConfigPath, "<?php\n\ndeclare(strict_types=1);\n\nreturn ['blocked_ips' => ['203.0.113.5']];\n");

        return [
            'dir' => $dir,
            'env' => $envPath,
            'admin' => $adminConfigPath,
            'security' => $securityConfigPath,
        ];
    }

    protected function removeSettingsFiles(array $files): void
    {
        foreach (['env', 'admin', 'security'] as $key) {
            if (isset($files[$key]) && is_file($files[$key])) {
                unlink($files[$key]);
            }
        }

        if (isset($files['dir']) && is_dir($files['dir'])) {
            rmdir($files['dir']);
        }
    }

    protected function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        return $_SESSION['csrf_token'] ?? '';
    }

    protected function login(AdminController $controller): void
    {
        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'admin', 'password' => self::PASSWORD, 'csrf_token' => $token];
        $controller->handle('admin/login');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
    }
}
