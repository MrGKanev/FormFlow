<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminSettingsController;
use formflow\SqliteSubmissionRepository;

final class AdminSettingsControllerTest extends AdminDirectControllerTestCase
{
    private SqliteSubmissionRepository $submissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->submissions = new SqliteSubmissionRepository(':memory:');
    }

    private function controller(): AdminSettingsController
    {
        return new AdminSettingsController(
            $this->settingsService(),
            $this->submissions,
            null,
            2,
            $this->files['dir'],
            $this->audit,
            $this->auth(),
            $this->renderer()
        );
    }

    /** @return array<string, string> */
    private function validSettings(array $overrides = []): array
    {
        return $overrides + [
            'app_env' => 'production',
            'app_url' => 'https://forms.example.com',
            'mailer_dsn' => '',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'user',
            'smtp_password' => 'pass',
            'mail_from' => 'forms@example.com',
            'mail_from_name' => 'formflow',
            'database_path' => 'storage/submissions.sqlite',
            'retention_days' => '180',
            'admin_username' => 'admin',
            'login_rate_limit_max' => '5',
            'login_rate_limit_window_minutes' => '15',
            'blocked_ips' => '203.0.113.5',
        ];
    }

    public function testSettingsRejectBadCsrfForEveryActionWithoutTouchingFilesOrAudit(): void
    {
        $before = $this->fileHashes();
        $controller = $this->controller();

        foreach (['save', 'cleanup', 'generate_recovery', 'generate_totp', 'test_email'] as $action) {
            $this->post($this->validSettings(['action' => $action, 'csrf_token' => 'wrong']), withToken: false);
            self::assertSame(419, $controller->settings()['status'], $action);
        }

        self::assertSame($before, $this->fileHashes());
        self::assertSame([], $this->auditEntries());
    }

    public function testSettingsTabSelectionFromQueryAndUnknownTabFallsBackToGeneral(): void
    {
        $controller = $this->controller();

        foreach (['general', 'delivery', 'protection', 'admin', 'maintenance'] as $tab) {
            $_GET = ['tab' => $tab];
            $body = $controller->settings()['body'];
            foreach (array_diff(['general', 'delivery', 'protection', 'admin', 'maintenance'], [$tab]) as $other) {
                self::assertDoesNotMatchRegularExpression('#href="/admin/settings\?tab=' . $other . '" aria-current="page"#', $body, $tab . ' vs ' . $other);
            }
            self::assertMatchesRegularExpression('#href="/admin/settings\?tab=' . $tab . '" aria-current="page"#', $body);
        }

        $_GET = ['tab' => '"><script>'];
        $body = $controller->settings()['body'];
        self::assertMatchesRegularExpression('#href="/admin/settings\?tab=general" aria-current="page"#', $body);
        self::assertStringNotContainsString('"><script>', $body);
    }

    public function testSaveRedirectsBackToTheSubmittedTabAndNormalizesUnknownTabs(): void
    {
        $controller = $this->controller();

        $this->post($this->validSettings(['tab' => 'delivery']));
        self::assertSame('/admin/settings?tab=delivery&saved=1', $controller->settings()['redirect']);

        $this->post($this->validSettings(['tab' => 'nonsense']));
        self::assertSame('/admin/settings?tab=general&saved=1', $controller->settings()['redirect']);
        self::assertSame(['settings.update', 'settings.update'], array_column($this->auditEntries(), 'action'));
        self::assertSame('admin', $this->auditEntries()[0]['username']);
    }

    public function testSpecialActionsKeepTheTabAndShowTheirNotice(): void
    {
        $controller = $this->controller();

        $this->post(['action' => 'cleanup', 'retention_days' => '30']);
        $response = $controller->settings();
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('Deleted 0 old submissions.', $response['body']);
        self::assertMatchesRegularExpression('#href="/admin/settings\?tab=maintenance" aria-current="page"#', $response['body']);

        $this->post(['action' => 'generate_totp', 'tab' => 'protection']);
        $response = $controller->settings();
        self::assertStringContainsString('TOTP secret generated.', $response['body']);
        self::assertMatchesRegularExpression('#href="/admin/settings\?tab=protection" aria-current="page"#', $response['body']);

        $this->post(['action' => 'generate_recovery']);
        self::assertStringContainsString('Recovery token generated.', $controller->settings()['body']);

        self::assertSame(['retention.cleanup', 'settings.totp', 'settings.recovery_token'], array_column($this->auditEntries(), 'action'));
        self::assertStringContainsString('Deleted 0 submissions older than 30 days.', $this->auditEntries()[0]['detail']);
        self::assertMatchesRegularExpression("/ADMIN_TOTP_SECRET='[A-Z2-7]+'/", (string) file_get_contents($this->files['env']));
        self::assertStringContainsString('RECOVERY_TOKEN_HASH=', (string) file_get_contents($this->files['env']));
    }

    public function testTestEmailWithoutMailerOrWithBadRecipientReturns422AndAuditsNothing(): void
    {
        $this->post(['action' => 'test_email', 'test_email_to' => 'someone@example.com', 'tab' => 'delivery']);
        $response = $this->controller()->settings();

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('mail service is not available', $response['body']);
        self::assertSame([], $this->auditEntries());
    }

    public function testInvalidSettingsReturn422KeepTypedValuesAndLeaveEveryFileUntouched(): void
    {
        $before = $this->fileHashes();
        $this->post($this->validSettings(['blocked_ips' => 'not-an-ip', 'app_url' => 'https://typed.example.net']));

        $response = $this->controller()->settings();

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('https://typed.example.net', $response['body']);
        self::assertSame($before, $this->fileHashes());
        self::assertSame([], $this->auditEntries());
    }

    public function testFailedConfigWriteReturnsErrorRollsBackEarlierFilesAndSkipsAudit(): void
    {
        // A symlink loop makes the admin config write fail after the env file was written.
        $envBefore = (string) file_get_contents($this->files['env']);
        $securityBefore = (string) file_get_contents($this->files['security']);
        unlink($this->files['admin']);
        symlink($this->files['admin'], $this->files['admin']);
        $this->post($this->validSettings(['app_url' => 'https://after-failure.example.net']));

        try {
            $response = $this->controller()->settings();
        } finally {
            unlink($this->files['admin']);
            file_put_contents($this->files['admin'], "<?php return [];\n");
        }

        self::assertSame(422, $response['status']);
        self::assertNull($response['redirect']);
        self::assertStringContainsString('symlink chain is too long', $response['body']);
        self::assertSame([], $this->auditEntries());
        self::assertSame($envBefore, (string) file_get_contents($this->files['env']), 'env must be rolled back');
        self::assertSame($securityBefore, (string) file_get_contents($this->files['security']));
    }

    public function testIntegrationsRejectBadCsrfAndInvalidUrlsWithoutWriting(): void
    {
        $before = $this->fileHashes();
        $controller = $this->controller();

        $this->post(['slack_webhook_url' => 'https://hooks.slack.com/x'], withToken: false);
        self::assertSame(419, $controller->integrations()['status']);

        $this->post(['slack_webhook_url' => 'javascript:alert(1)', 'discord_webhook_url' => 'https://typed.example/hook']);
        $response = $controller->integrations();
        self::assertSame(422, $response['status']);
        self::assertStringContainsString('https://typed.example/hook', $response['body']);
        self::assertSame($before, $this->fileHashes());
        self::assertSame([], $this->auditEntries());
    }

    public function testIntegrationsSaveWritesEnvRedirectsAndAudits(): void
    {
        $this->post(['slack_webhook_url' => 'https://hooks.slack.com/services/ok']);

        $response = $this->controller()->integrations();

        self::assertSame('/admin/integrations?saved=1', $response['redirect']);
        self::assertStringContainsString('hooks.slack.com/services/ok', (string) file_get_contents($this->files['env']));
        self::assertSame(['integrations.update'], array_column($this->auditEntries(), 'action'));
    }

    public function testGeoipImportRejectsGetBadCsrfAndMissingUpload(): void
    {
        $controller = $this->controller();
        self::assertSame(405, $controller->geoipImport()['status']);

        $this->post([], withToken: false);
        self::assertSame(419, $controller->geoipImport()['status']);

        $this->post();
        unset($_FILES['geoip_database']);
        $response = $controller->geoipImport();
        self::assertSame(422, $response['status']);
        self::assertStringContainsString('Choose a MaxMind .mmdb file', $response['body']);
        self::assertSame([], $this->auditEntries());
    }

    public function testHealthEndpointSettingsAreShownAndSavedFromTheMaintenanceTab(): void
    {
        $_GET = ['tab' => 'maintenance'];
        $body = $this->controller()->settings()['body'];
        self::assertStringContainsString('name="health_enabled"', $body);
        self::assertStringContainsString('name="health_sections[]" value="mail_queue"', $body);

        $this->post($this->validSettings(['tab' => 'maintenance', 'health_enabled' => '0', 'health_sections' => ['', 'database']]));
        $response = $this->controller()->settings();

        self::assertSame('/admin/settings?tab=maintenance&saved=1', $response['redirect']);
        $env = (string) file_get_contents($this->files['env']);
        self::assertStringContainsString("HEALTH_ENABLED='0'", $env);
        self::assertStringContainsString("HEALTH_SECTIONS='database'", $env);

        // The real form posts only its own fields; the rest comes from the stored settings.
        $this->post(['tab' => 'maintenance', 'action' => 'save', 'health_enabled' => '1', 'health_sections' => ['', 'database']]);
        self::assertSame('/admin/settings?tab=maintenance&saved=1', $this->controller()->settings()['redirect']);
        self::assertStringContainsString("HEALTH_ENABLED='1'", (string) file_get_contents($this->files['env']));

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $_GET = ['tab' => 'maintenance'];
        $body = $this->controller()->settings()['body'];
        self::assertMatchesRegularExpression('#name="health_sections\[\]" value="database"[^>]* checked#', $body);
        self::assertDoesNotMatchRegularExpression('#name="health_sections\[\]" value="backup"[^>]* checked#', $body);
    }
}
