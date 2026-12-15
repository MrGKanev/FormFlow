<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\SqliteAuditLogRepository;
use formflow\SqliteFormRepository;
use formflow\SqliteSubmissionRepository;

final class AdminExportConfigurationTest extends AdminTestCase
{
    public function testPublicExportConfigurationRequiresAuthenticationAndCsrfAndSurvivesFormEdits(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-admin-export-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $root = (string) realpath($directory);
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => '<script>alert(1)</script>', 'email' => 'private@example.com'], null);
        $submissions->setApproval($id, 'approved');
        $repository = new SqliteFormRepository(':memory:');
        $forms = ['contact' => ['recipient' => 'admin@example.com', 'allowed_origins' => ['https://example.com']]];
        $controller = $this->makeController(submissions: $submissions, forms: $forms, formRepository: $repository, root: $root);
        try {
            self::assertSame(302, $controller->handle('admin/forms/contact/exports')['status']);
            $this->login($controller);
            self::assertSame(200, $controller->handle('admin/forms/contact/exports')['status']);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['action' => 'save', 'export' => ['enabled' => '1', 'fields' => 'name', 'mapping' => 'name | title', 'filters' => 'name | contains | script', 'destinations' => 'csv | entries.csv', 'cron' => '0 */3 * * *', 'version_limit' => '2', 'deliveries' => [['enabled' => '1', 'type' => 's3', 'endpoint' => 'https://storage.example.com', 'bucket' => 'public-data', 'access_key_env' => 'FORMFLOW_EXPORT_S3_ACCESS', 'secret_key_env' => 'FORMFLOW_EXPORT_S3_SECRET']]]];
            self::assertSame(419, $controller->handle('admin/forms/contact/exports')['status']);
            self::assertSame([], $repository->all());
            $_POST['csrf_token'] = $this->csrfToken();
            self::assertSame(200, $controller->handle('admin/forms/contact/exports')['status']);
            self::assertSame(['name'], $repository->all()['contact']['export']['fields']);
            self::assertSame(['name' => 'title'], $repository->all()['contact']['export']['mapping']);
            self::assertSame([['filename' => 'entries.csv', 'format' => 'csv']], $repository->all()['contact']['export']['destinations']);
            $controller = $this->makeController(submissions: $submissions, forms: $repository->all(), formRepository: $repository, root: $root);
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $this->login($controller);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['action' => 'preview', 'csrf_token' => $this->csrfToken()];
            $preview = $controller->handle('admin/forms/contact/exports');
            self::assertSame(200, $preview['status']);
            self::assertStringContainsString('&lt;script&gt;', $preview['body']);
            self::assertStringNotContainsString('private@example.com', $preview['body']);
            $_POST['action'] = 'export';
            self::assertSame(200, $controller->handle('admin/forms/contact/exports')['status']);
            $state = (new \formflow\FormExportService($root, $submissions))->status('contact');
            self::assertSame(1, $state['record_count']);
            self::assertCount(2, $state['files']);
            self::assertNotEmpty($state['version']);
            self::assertCount(1, (new \formflow\ExportVersions($root))->all('contact'));
            $_POST = ['recipient' => 'changed@example.com', 'allowed_origins' => 'https://example.com', 'csrf_token' => $this->csrfToken()];
            self::assertSame(302, $controller->handle('admin/forms/contact/edit')['status']);
            self::assertSame(['name'], $repository->all()['contact']['export']['fields']);
            self::assertTrue($repository->all()['contact']['export']['enabled']);
            self::assertSame('0 */3 * * *', $repository->all()['contact']['export']['cron']);
            self::assertSame(2, $repository->all()['contact']['export']['version_limit']);
            self::assertSame('s3', $repository->all()['contact']['export']['deliveries'][0]['type']);
        } finally {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testExportConnectionActionsRequireAuthenticationAndCsrfWithoutLeakingEnvironment(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-admin-connection-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $root = (string) realpath($directory);
        $audit = new SqliteAuditLogRepository(':memory:');
        $secret = 'connection-secret-must-never-be-rendered';
        $targets = [
            ['type' => 'git', 'repository' => 'https://git.example.com/team/site.git', 'token_env' => 'FORMFLOW_GIT_TOKEN_CONNECTION_TEST'],
            ['type' => 's3', 'endpoint' => 'https://storage.example.com', 'bucket' => 'public-data', 'access_key_env' => 'FORMFLOW_EXPORT_CONNECTION_TEST', 'secret_key_env' => 'FORMFLOW_EXPORT_CONNECTION_TEST'],
            ['type' => 'sftp', 'host' => 'example.com', 'username' => 'publisher', 'directory' => '/srv/data', 'private_key_env' => 'FORMFLOW_EXPORT_CONNECTION_TEST', 'known_hosts_env' => 'FORMFLOW_EXPORT_CONNECTION_TEST'],
            ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_CONNECTION_TEST'],
        ];
        // Malformed credentials keep HTTP and SFTP connection failures local.
        putenv('FORMFLOW_EXPORT_CONNECTION_TEST=' . $secret . "\n");
        putenv('FORMFLOW_GIT_TOKEN_CONNECTION_TEST');
        try {
            foreach ($targets as $target) {
                $_SESSION = [];
                $forms = ['contact' => ['recipient' => 'admin@example.com', 'export' => ['fields' => ['name'], 'deliveries' => [$target]]]];
                $controller = $this->makeController(forms: $forms, auditLog: $audit, root: $root);
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'test', 'csrf_token' => 'forged'];
                $before = $audit->list();
                self::assertSame(302, $controller->handle('admin/forms/contact/exports')['status'], $target['type']);
                self::assertSame($before, $audit->list());
                $this->login($controller);
                $before = $audit->list();
                $_SERVER['REQUEST_METHOD'] = 'POST';
                foreach ([null, 'forged'] as $token) {
                    $_POST = ['action' => 'test'];
                    if ($token !== null) {
                        $_POST['csrf_token'] = $token;
                    }
                    $response = $controller->handle('admin/forms/contact/exports');
                    self::assertSame(419, $response['status'], $target['type']);
                    self::assertStringNotContainsString($secret, $response['body']);
                    self::assertSame($before, $audit->list());
                }
                $_POST['csrf_token'] = $this->csrfToken();
                $response = $controller->handle('admin/forms/contact/exports');
                self::assertSame(422, $response['status']);
                self::assertStringContainsString('Export operation failed.', $response['body']);
                self::assertStringNotContainsString($secret, $response['body']);
                self::assertSame($before, $audit->list());
                self::assertStringNotContainsString($secret, json_encode($audit->list(), JSON_THROW_ON_ERROR));
            }
        } finally {
            putenv('FORMFLOW_EXPORT_CONNECTION_TEST');
            putenv('FORMFLOW_GIT_TOKEN_CONNECTION_TEST');
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testExportModeIsSavedFromTheFormAndRejectsUnknownValues(): void
    {
        $repository = new SqliteFormRepository(':memory:');
        $forms = ['contact' => ['recipient' => 'admin@example.com', 'allowed_origins' => ['https://example.com']]];
        $controller = $this->makeController(forms: $forms, formRepository: $repository);
        $this->login($controller);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'save', 'csrf_token' => $this->csrfToken(), 'export' => ['enabled' => '1', 'fields' => 'name', 'mode' => 'incremental']];
        $controller->handle('admin/forms/contact/exports');
        self::assertSame('incremental', $repository->all()['contact']['export']['mode']);
        self::assertStringContainsString('<option value="incremental" selected', $controller->handle('admin/forms/contact/exports')['body']);

        $_POST['export']['mode'] = 'delta';
        $controller->handle('admin/forms/contact/exports');
        self::assertSame('incremental', $repository->all()['contact']['export']['mode']);
    }
}
