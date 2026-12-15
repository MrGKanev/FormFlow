<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminSubmissionController;
use formflow\SqliteAuditLogRepository;
use formflow\SqliteSubmissionRepository;
use formflow\SqliteWebhookDeliveryRepository;
use formflow\Tests\Fakes\FakeMailSender;

final class AdminSubmissionPagesTest extends AdminTestCase
{
    public function testDashboardListsSubmissionsWhenAuthenticated(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $submissions->create('contact', ['name' => 'Ada'], null);

        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);

        $result = $controller->handle('admin');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('contact', $result['body']);
        $this->assertStringContainsString('href="/admin/submissions/1"', $result['body']);
        $this->assertStringContainsString('Open</a>', $result['body']);
    }

    public function testSubmissionDetailReturns404ForUnknownId(): void
    {
        $controller = $this->makeController();
        $this->login($controller);

        $result = $controller->handle('admin/submissions/999');

        $this->assertSame(404, $result['status']);
    }

    public function testSubmissionDetailReturns200ForKnownId(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null);

        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);

        $result = $controller->handle('admin/submissions/' . $id);

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('Ada', $result['body']);
    }

    public function testSubmissionUploadDownloadReturnsStoredFile(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-admin-upload-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $path = $directory . '/stored-file.txt';
        file_put_contents($path, 'upload-content');
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', [
            'attachment' => [
                'type' => 'upload',
                'original_name' => 'notes.txt',
                'stored_name' => 'stored-file.txt',
                'size_bytes' => 14,
                'mime_type' => 'text/plain',
            ],
        ], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions, uploadDirectory: $directory);
        $this->login($controller);

        try {
            $detail = $controller->handle('admin/submissions/' . $id);
            $download = $controller->handle('admin/submissions/' . $id . '/uploads/attachment');

            $this->assertStringContainsString('/admin/submissions/' . $id . '/uploads/attachment', $detail['body']);
            $this->assertSame(200, $download['status']);
            $this->assertSame('upload-content', $download['body']);
            $this->assertSame('text/plain', $download['headers']['Content-Type']);
            $this->assertStringContainsString('notes.txt', $download['headers']['Content-Disposition']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testUploadDownloadSanitizesUntrustedHeaderMetadata(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-admin-upload-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/stored.txt', 'safe-content');
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', [
            'attachment' => [
                'type' => 'upload',
                'stored_name' => 'stored.txt',
                'original_name' => "notes\r\nX-Injected: true.txt",
                'mime_type' => "text/plain\r\nX-Injected: true",
            ],
        ], null);
        $controller = $this->makeController(submissions: $submissions, uploadDirectory: $directory);
        $this->login($controller);

        try {
            $result = $controller->handle('admin/submissions/' . $id . '/uploads/attachment');
            $this->assertSame(200, $result['status']);
            $this->assertSame('application/octet-stream', $result['headers']['Content-Type']);
            $this->assertStringNotContainsString("\r", $result['headers']['Content-Disposition']);
            $this->assertStringNotContainsString("\n", $result['headers']['Content-Disposition']);
        } finally {
            unlink($directory . '/stored.txt');
            rmdir($directory);
        }
    }

    public function testUploadDownloadRejectsUnconfiguredDirectory(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', [
            'attachment' => ['type' => 'upload', 'stored_name' => '.DS_Store'],
        ], null);
        $controller = $this->makeController(submissions: $submissions);
        $this->login($controller);

        $this->assertSame(404, $controller->handle('admin/submissions/' . $id . '/uploads/attachment')['status']);
    }

    public function testPublicationApprovalRequiresCsrfAndDoesNotChangeEmailStatus(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null, 'pending_mail');
        $controller = $this->makeController(submissions: $submissions);
        $this->login($controller);
        self::assertSame('pending', $submissions->find($id)['publication_approval']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'publication_approval', 'approval' => 'approved'];
        self::assertSame(419, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        $_POST['csrf_token'] = $this->csrfToken();
        self::assertSame(302, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        self::assertSame('approved', $submissions->find($id)['publication_approval']);
        self::assertSame('pending_mail', $submissions->find($id)['status']);
        $_POST['approval'] = 'invalid';
        self::assertSame(422, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        self::assertSame('approved', $submissions->find($id)['publication_approval']);
    }

    public function testSubmissionActionsReviewDeleteAndExport(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null);
        $audit = new SqliteAuditLogRepository(':memory:');
        $controller = $this->makeController(['203.0.113.10'], $submissions, auditLog: $audit);
        $this->login($controller);

        $controller->handle('admin/submissions/' . $id);
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'review', 'csrf_token' => $token];
        $reviewResult = $controller->handle('admin/submissions/' . $id . '/action');
        $this->assertSame(302, $reviewResult['status']);
        $this->assertNotEmpty($submissions->find($id)['reviewed_at']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $export = $controller->handle('admin/export');
        $this->assertSame(200, $export['status']);
        $this->assertIsCallable($export['body']);
        ob_start();
        ($export['body'])();
        $this->assertStringContainsString('payload_json', (string) ob_get_clean());
        $this->assertSame('text/csv; charset=utf-8', $export['headers']['Content-Type']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'delete', 'csrf_token' => $token];
        $deleteResult = $controller->handle('admin/submissions/' . $id . '/action');
        $this->assertSame(302, $deleteResult['status']);
        $this->assertNull($submissions->find($id));
        $this->assertNotSame([], $audit->list());
    }

    public function testInternalNotesAndTagsRequireCsrfAndAreEscaped(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);
        $controller->handle('admin/submissions/' . $id);
        $token = $this->csrfToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'internal_notes', 'internal_tags' => 'urgent, lead, urgent', 'internal_notes' => '<script>alert(1)</script>', 'csrf_token' => 'wrong'];
        self::assertSame(419, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        self::assertNull($submissions->find($id)['internal_notes']);
        $_POST['csrf_token'] = $token;
        self::assertSame(302, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        self::assertSame(['urgent', 'lead'], json_decode($submissions->find($id)['internal_tags'], true));
        self::assertStringNotContainsString('alert(1)', $submissions->find($id)['payload']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $detail = $controller->handle('admin/submissions/' . $id);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $detail['body']);
        self::assertStringNotContainsString('<script>alert(1)</script>', $detail['body']);
        $dashboard = $controller->handle('admin');
        self::assertStringContainsString('urgent, lead', $dashboard['body']);
        $_GET = ['q' => 'urgent'];
        self::assertStringContainsString('urgent, lead', $controller->handle('admin')['body']);
        $_GET = ['q' => 'no-such-tag-or-note'];
        self::assertStringContainsString('No submissions match', $controller->handle('admin')['body']);
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'internal_notes', 'internal_tags' => str_repeat('x', 41), 'internal_notes' => 'changed', 'csrf_token' => $token];
        self::assertSame(422, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        self::assertSame('<script>alert(1)</script>', $submissions->find($id)['internal_notes']);
    }

    public function testCsvSafeCellNeutralizesFormulaInjection(): void
    {
        $controller = (new \ReflectionClass(AdminSubmissionController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AdminSubmissionController::class, 'csvSafeCell');

        $this->assertSame("'=HYPERLINK(\"http://evil/\",\"x\")", $method->invoke($controller, '=HYPERLINK("http://evil/","x")'));
        $this->assertSame("'+1", $method->invoke($controller, '+1'));
        $this->assertSame("'-1", $method->invoke($controller, '-1'));
        $this->assertSame("'@SUM(1)", $method->invoke($controller, '@SUM(1)'));
        $this->assertSame('Ada', $method->invoke($controller, 'Ada'));
        $this->assertSame('', $method->invoke($controller, ''));
    }

    public function testSubmissionResendUsesMailSender(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['email' => 'ada@example.com'], null, 'failed');
        $mailSender = new FakeMailSender();
        $controller = $this->makeController(
            ['203.0.113.10'],
            $submissions,
            forms: ['contact' => ['recipient' => 'hello@example.com', 'subject' => 'Contact']],
            mailSender: $mailSender
        );
        $this->login($controller);

        $controller->handle('admin/submissions/' . $id);
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'resend', 'csrf_token' => $token];

        $result = $controller->handle('admin/submissions/' . $id . '/action');

        $this->assertSame(302, $result['status']);
        $this->assertCount(1, $mailSender->sentMessages);
        $this->assertSame('sent', $submissions->find($id)['status']);
    }

    public function testDeliveryAndAuditPagesRender(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $submissions->create('contact', ['name' => 'Ada'], null, 'failed');
        $webhookDeliveries = new SqliteWebhookDeliveryRepository(':memory:');
        $webhookDeliveries->record('contact', 'slack', 'failed', 3, 'Webhook returned HTTP 500.');
        $audit = new SqliteAuditLogRepository(':memory:');
        $audit->record('admin', 'test.action', 'Something happened.');
        $controller = $this->makeController(
            ['203.0.113.10'],
            $submissions,
            auditLog: $audit,
            webhookDeliveries: $webhookDeliveries
        );
        $this->login($controller);

        $delivery = $controller->handle('admin/delivery');
        $auditPage = $controller->handle('admin/audit');

        $this->assertSame(200, $delivery['status']);
        $this->assertStringContainsString('Delivery log', $delivery['body']);
        $this->assertStringContainsString('Integration deliveries', $delivery['body']);
        $this->assertStringContainsString('Slack', $delivery['body']);
        $this->assertSame(200, $auditPage['status']);
        $this->assertStringContainsString('test.action', $auditPage['body']);
    }

    public function testAnalyticsPageRendersSourceBackedMetrics(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null);
        $submissions->markSent($id);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);

        $_GET = ['days' => '7', 'form_id' => 'contact'];
        $result = $controller->handle('admin/analytics');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('<h1>Analytics</h1>', $result['body']);
        $this->assertStringContainsString('Delivery rate', $result['body']);
        $this->assertStringContainsString('Unique emails', $result['body']);
        $this->assertStringContainsString('Export CSV', $result['body']);
        $this->assertStringContainsString('People and submissions by form', $result['body']);
        $this->assertStringContainsString('100.0%', $result['body']);
    }

    public function testAnalyticsCsvExportsFilteredCounts(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $submissions->create('newsletter', ['email' => 'ada@example.com'], null, 'sent');
        $submissions->create('newsletter', ['email' => 'ADA@example.com'], null);
        $submissions->create('contact', ['email' => 'other@example.com'], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);
        $_GET = ['days' => '7', 'form_id' => 'newsletter', 'format' => 'csv'];
        $result = $controller->handle('admin/analytics');
        $this->assertSame(200, $result['status']);
        $this->assertSame('text/csv; charset=utf-8', $result['headers']['Content-Type']);
        $this->assertStringContainsString("newsletter,2,2,1,1", $result['body']);
        $this->assertStringNotContainsString('contact', $result['body']);
        $this->assertStringNotContainsString('@example.com', $result['body']);
    }

    public function testAnalyticsPageRendersEmptyStateWithoutSubmissions(): void
    {
        $controller = $this->makeController(submissions: new SqliteSubmissionRepository(':memory:'));
        $this->login($controller);

        $result = $controller->handle('admin/analytics');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('<h1>Analytics</h1>', $result['body']);
        $this->assertStringContainsString('No submissions in this period.', $result['body']);
        $this->assertStringContainsString('0.0%', $result['body']);
    }

    public function testWebhookReplayRouteCreatesNewQueuedDelivery(): void
    {
        $deliveries = new SqliteWebhookDeliveryRepository(':memory:');
        $deliveries->record(
            'contact',
            'generic',
            'failed',
            2,
            'HTTP 500',
            'https://example.test/hook',
            ['form_id' => 'contact']
        );
        $id = (int) $deliveries->deliveryLog()[0]['id'];
        $controller = $this->makeController(webhookDeliveries: $deliveries);
        $this->login($controller);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => $this->csrfToken()];
        $result = $controller->handle('admin/delivery/' . $id . '/replay');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin/delivery', $result['redirect']);
        $this->assertCount(2, $deliveries->deliveryLog());
        $this->assertSame('pending', $deliveries->deliveryLog()[0]['status']);
    }

    public function testDashboardFiltersIncludeSearchDatesAndPageSize(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $submissions->create('contact', ['name' => 'Ada', 'email' => 'ada@example.com'], null);
        $submissions->create('support', ['name' => 'Grace'], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);

        $_GET = [
            'q' => 'ada@example.com',
            'date_from' => '2000-01-01',
            'date_to' => '2999-12-31',
            'per_page' => '50',
        ];

        $result = $controller->handle('admin');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('value="ada@example.com"', $result['body']);
        $this->assertStringContainsString('value="2000-01-01"', $result['body']);
        $this->assertStringContainsString('<option value="50" selected', $result['body']);
    }

    public function testInternalNotesRejectMalformedInputAndNeverAppearInCsv(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada'], null);
        $submissions->updateInternalNotes($id, 'PRIVATE-NOTE', ['private-tag']);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);
        $controller->handle('admin/submissions/' . $id);
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        foreach ([
            ['internal_notes' => ['array'], 'internal_tags' => ''],
            ['internal_notes' => 'x', 'internal_tags' => ['array']],
            ['internal_notes' => 'x'],
        ] as $input) {
            $_POST = ['action' => 'internal_notes', 'csrf_token' => $token] + $input;
            $this->assertSame(422, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        }
        $_POST = ['action' => 'internal_notes', 'internal_notes' => 'x', 'internal_tags' => "bad\x07tag", 'csrf_token' => $token];
        $this->assertSame(422, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        $_POST = ['action' => 'internal_notes', 'internal_notes' => 'x', 'internal_tags' => implode(',', range(1, 11)), 'csrf_token' => $token];
        $this->assertSame(422, $controller->handle('admin/submissions/' . $id . '/action')['status']);
        $_POST = ['action' => 'internal_notes', 'internal_notes' => 'x', 'internal_tags' => '', 'csrf_token' => $token];
        $this->assertSame(404, $controller->handle('admin/submissions/999/action')['status']);
        $this->assertSame('PRIVATE-NOTE', $submissions->find($id)['internal_notes']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $export = $controller->handle('admin/export');
        ob_start();
        ($export['body'])();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString('Ada', $csv);
        $this->assertStringNotContainsString('PRIVATE-NOTE', $csv);
        $this->assertStringNotContainsString('private-tag', $csv);
    }
}
