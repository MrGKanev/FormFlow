<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminExportController;
use formflow\Admin\AdminViewRenderer;
use formflow\AdminAuth;
use formflow\ExportDelivery;
use formflow\SqliteAuditLogRepository;
use formflow\SqliteFormRepository;
use formflow\SqliteRateLimiter;
use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminExportControllerTest extends TestCase
{
    private string $root;
    private array $environment;
    private array $session;
    private array $post;
    private mixed $requestMethod;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-admin-export-test-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->root = (string) realpath($directory);
        $this->session = $_SESSION ?? [];
        $this->post = $_POST;
        $this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SESSION = ['csrf_token' => 'connection-test', 'admin_username' => 'admin'];
        $_POST = ['action' => 'test', 'csrf_token' => 'connection-test'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        mkdir($this->root . '/bin');
        file_put_contents($this->root . '/bin/git', <<<'SH'
#!/bin/sh
printf '%s\n' "$@" >> "$FORMFLOW_EXPORT_TEST_GIT_LOG"
exit 0
SH);
        chmod($this->root . '/bin/git', 0700);
        file_put_contents($this->root . '/key', 'private-key');
        file_put_contents($this->root . '/hosts', 'known-hosts');
        $values = [
            'PATH' => $this->root . '/bin:' . getenv('PATH'),
            'FORMFLOW_EXPORT_TEST_GIT_LOG' => $this->root . '/git.log',
            'FORMFLOW_EXPORT_TEST_ACCESS' => 'secret-access', 'FORMFLOW_EXPORT_TEST_SECRET' => 'secret-key',
            'FORMFLOW_EXPORT_TEST_TOKEN' => 'secret-token', 'FORMFLOW_EXPORT_TEST_KEY' => $this->root . '/key',
            'FORMFLOW_EXPORT_TEST_HOSTS' => $this->root . '/hosts',
        ];
        foreach ($values as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $_SESSION = $this->session;
        $_POST = $this->post;
        if ($this->requestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->requestMethod;
        }
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function controller(array $export, ExportDelivery $delivery, SqliteAuditLogRepository $audit): AdminExportController
    {
        return new AdminExportController(
            ['contact' => ['export' => ['fields' => ['name']] + $export]], new SqliteFormRepository(':memory:'),
            new SqliteSubmissionRepository(':memory:'), $this->root, $audit,
            new AdminAuth('admin', '', new SqliteRateLimiter(':memory:'), 5, 15), new AdminViewRenderer(), $delivery
        );
    }

    public static function connectionConfigurations(): iterable
    {
        $primary = ['repository' => 'git@example.com:primary.git', 'branch' => 'primary'];
        $git = ['type' => 'git', 'repository' => 'git@example.com:mirror.git', 'branch' => 'mirror'];
        $s3 = ['type' => 's3', 'endpoint' => 'https://storage.example.com', 'bucket' => 'public-data', 'access_key_env' => 'FORMFLOW_EXPORT_TEST_ACCESS', 'secret_key_env' => 'FORMFLOW_EXPORT_TEST_SECRET'];
        $sftp = ['type' => 'sftp', 'host' => 'example.com', 'username' => 'publisher', 'directory' => '/srv/data', 'private_key_env' => 'FORMFLOW_EXPORT_TEST_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_TEST_HOSTS'];
        $cloudflare = ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN'];
        $head = ['https://storage.example.com/public-data', 'HEAD'];
        $get = ['https://api.cloudflare.com/client/v4/accounts/' . str_repeat('a', 32) . '/pages/projects/public-directory', 'GET'];
        yield 'primary Git' => [$primary, [], 0, ['primary']];
        yield 'additional Git' => [['deliveries' => [$git]], [], 0, ['mirror']];
        yield 'S3' => [['deliveries' => [$s3]], [$head], 0, []];
        yield 'SFTP' => [['deliveries' => [$sftp]], [], 1, []];
        yield 'Cloudflare' => [['deliveries' => [$cloudflare]], [$get], 0, []];
        yield 'all configured targets' => [$primary + ['deliveries' => [$git, $s3, $sftp, $cloudflare]], [$head, $get], 1, ['primary', 'mirror']];
    }

    #[DataProvider('connectionConfigurations')]
    public function testConnectionActionChecksEveryConfiguredDestination(array $export, array $expectedHttp, int $expectedSftp, array $branches): void
    {
        $http = [];
        $sftp = 0;
        $delivery = new ExportDelivery($this->root, static function (string $url, string $body, array $headers, array $options) use (&$http): array {
            $http[] = [$url, $options[CURLOPT_CUSTOMREQUEST]];
            return ['statusCode' => 200, 'body' => '{"success":true,"result":[]}', 'error' => ''];
        }, static function (array $command) use (&$sftp): int {
            $sftp++;
            self::assertSame('sftp', $command[0]);
            self::assertSame("pwd\n", file_get_contents($command[array_search('-b', $command, true) + 1]));
            return 0;
        });
        $audit = new SqliteAuditLogRepository(':memory:');
        $response = $this->controller($export, $delivery, $audit)->handle('contact');
        self::assertSame(200, $response['status']);
        self::assertSame($expectedHttp, $http);
        self::assertSame($expectedSftp, $sftp);
        $git = is_file($this->root . '/git.log') ? file($this->root . '/git.log', FILE_IGNORE_NEW_LINES) : [];
        self::assertSame(count($branches), count(array_keys($git, 'ls-remote', true)));
        foreach ($branches as $branch) {
            self::assertContains('refs/heads/' . $branch, $git);
        }
        self::assertSame(1, $audit->count());
        self::assertSame('form.export.test', $audit->list()[0]['action']);
        self::assertSame('admin', $audit->list()[0]['username']);
        foreach (['secret-access', 'secret-key', 'secret-token', 'private-key', $this->root . '/key'] as $secret) {
            self::assertStringNotContainsString($secret, $response['body'] . json_encode($audit->list(), JSON_THROW_ON_ERROR));
        }
    }

    public function testConnectionActionWithoutTargetsExplainsMissingConfiguration(): void
    {
        $delivery = new ExportDelivery($this->root,
            static function (): never { self::fail('No HTTP request is allowed without a target.'); },
            static function (): never { self::fail('No process is allowed without a target.'); }
        );
        $audit = new SqliteAuditLogRepository(':memory:');
        $response = $this->controller([], $delivery, $audit)->handle('contact');
        self::assertSame(422, $response['status']);
        self::assertStringContainsString('Configure a repository or delivery destination before testing connections.', $response['body']);
        self::assertSame(0, $audit->count());
        self::assertFileDoesNotExist($this->root . '/git.log');
    }
    public function testExportPageStillRendersWhenAnArchivedManifestIsCorrupt(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $directory = $this->root . '/storage/export-versions/' . hash('sha256', 'contact') . '/' . str_repeat('b', 64);
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/manifest.json', '{broken');
        $audit = new SqliteAuditLogRepository(':memory:');
        $response = $this->controller([], new ExportDelivery($this->root), $audit)->handle('contact');
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('Retained local versions', $response['body']);
        self::assertStringNotContainsString('{broken', $response['body']);
        self::assertSame(0, $audit->count());
        self::assertSame('{broken', file_get_contents($directory . '/manifest.json'));
    }

}
