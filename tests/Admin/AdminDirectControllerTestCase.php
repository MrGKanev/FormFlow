<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminSettingsService;
use formflow\Admin\AdminViewRenderer;
use formflow\AdminAuth;
use formflow\SqliteAuditLogRepository;
use formflow\SqliteRateLimiter;

/** Shared wiring for tests that drive a single admin controller without the router. */
abstract class AdminDirectControllerTestCase extends AdminTestCase
{
    protected SqliteAuditLogRepository $audit;

    /** @var array{dir: string, env: string, admin: string, security: string} */
    protected array $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->audit = new SqliteAuditLogRepository(':memory:');
        $this->files = $this->settingsFiles();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['csrf_token'] = 'direct-test-token';
        $_SESSION['admin_username'] = 'admin';
    }

    protected function tearDown(): void
    {
        $this->removeSettingsFiles($this->files);
        parent::tearDown();
    }

    protected function auth(): AdminAuth
    {
        return new AdminAuth('admin', password_hash(self::PASSWORD, PASSWORD_DEFAULT), new SqliteRateLimiter(':memory:'), 5, 15, null);
    }

    protected function settingsService(): AdminSettingsService
    {
        return new AdminSettingsService(['203.0.113.10'], $this->files['env'], $this->files['admin'], $this->files['security']);
    }

    protected function renderer(): AdminViewRenderer
    {
        return new AdminViewRenderer();
    }

    /** @param array<string, mixed> $post @return void */
    protected function post(array $post = [], bool $withToken = true): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $withToken ? $post + ['csrf_token' => 'direct-test-token'] : $post;
    }

    /** @return list<array{action: string, detail: string, username: string|null}> */
    protected function auditEntries(): array
    {
        return array_map(static fn (array $row): array => [
            'action' => (string) $row['action'],
            'detail' => (string) $row['detail'],
            'username' => $row['username'] === null ? null : (string) $row['username'],
        ], array_reverse($this->audit->list(100)));
    }

    /** @return array<string, string> */
    protected function fileHashes(): array
    {
        return array_map(static fn (string $path): string => (string) md5_file($path), [
            'env' => $this->files['env'], 'admin' => $this->files['admin'], 'security' => $this->files['security'],
        ]);
    }
}
