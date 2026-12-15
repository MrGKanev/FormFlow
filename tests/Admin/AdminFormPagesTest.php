<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\SqliteFormApiKeyRepository;
use formflow\SqliteFormRepository;

final class AdminFormPagesTest extends AdminTestCase
{
    public function testFormsPageListsConfiguredForms(): void
    {
        $files = $this->settingsFiles();

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $result = $controller->handle('admin/forms');

            $this->assertSame(200, $result['status']);
            $this->assertStringContainsString('contact', $result['body']);
            $this->assertStringContainsString('support@example.com', $result['body']);
            $this->assertStringContainsString('action=&quot;https://forms.example.com/contact&quot;', $result['body']);
            $this->assertStringContainsString('href="/admin/forms/new"', $result['body']);
            $this->assertStringNotContainsString('href="/admin/api-keys"', $result['body']);
            $this->assertStringNotContainsString('name="form_id"', $result['body']);
            $this->assertStringNotContainsString('name="allowed_fields[]"', $result['body']);
            $this->assertStringNotContainsString('name="custom_allowed_fields"', $result['body']);
            $this->assertStringNotContainsString('name="required_fields[]"', $result['body']);
            $this->assertStringNotContainsString('name="custom_required_fields"', $result['body']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testApiKeysRouteIsNotAvailable(): void
    {
        $controller = $this->makeController();
        $this->login($controller);

        $result = $controller->handle('admin/api-keys');

        $this->assertSame(404, $result['status']);
    }

    public function testNewFormPagePostCreatesFormAndRedirects(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $apiKeys = new SqliteFormApiKeyRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository, apiKeys: $apiKeys);
        $this->login($controller);

        $newPage = $controller->handle('admin/forms/new');
        $this->assertSame(200, $newPage['status']);
        $this->assertStringContainsString('Create form', $newPage['body']);
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'form_id' => 'newsletter',
            'recipient' => 'news@example.com',
            'allowed_origins' => "https://example.com\nhttps://www.example.com",
            'subject' => 'New newsletter signup',
            'success_redirect' => 'https://example.com/thanks',
            'rate_limit_max' => '3',
            'rate_limit_window' => '15',
            'daily_limit' => '50',
            'captcha_provider' => 'turnstile',
            'blocked_patterns' => "viagra\n<a href=",
            'upload_max_file_size_mb' => '6',
            'upload_max_files' => '2',
            'upload_allowed_extensions' => "pdf\nJPG",
            'delivery_channels' => ['slack', 'generic'],
            'slack_webhook_url' => 'https://hooks.slack.com/services/form-specific',
            'csrf_token' => $token,
        ];

        $result = $controller->handle('admin/forms/new');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin/forms', $result['redirect']);

        $forms = $formRepository->all();
        $this->assertArrayHasKey('newsletter', $forms);
        $this->assertSame('news@example.com', $forms['newsletter']['recipient']);
        $this->assertArrayNotHasKey('allowed_fields', $forms['newsletter']);
        $this->assertArrayNotHasKey('required_fields', $forms['newsletter']);
        $this->assertSame(['max' => 3, 'window_minutes' => 15], $forms['newsletter']['rate_limit_per_ip']);
        $this->assertSame('turnstile', $forms['newsletter']['captcha_provider']);
        $this->assertArrayNotHasKey('turnstile', $forms['newsletter']);
        $this->assertSame([
            'enabled' => true,
            'max_file_size_mb' => 6,
            'max_files' => 2,
            'allowed_extensions' => ['pdf', 'jpg'],
        ], $forms['newsletter']['uploads']);
        $this->assertSame(['slack', 'generic'], $forms['newsletter']['delivery_channels']);
        $this->assertArrayNotHasKey('notification_channels', $forms['newsletter']);
        $this->assertSame([
            'slack_webhook_url' => 'https://hooks.slack.com/services/form-specific',
        ], $forms['newsletter']['notification_overrides']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $apiKeys->get('newsletter'));
    }

    public function testGuidedFormCreationGeneratesIdAndKeepsOptionalFeaturesDisabled(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository);
        $this->login($controller);
        $controller->handle('admin/forms/new');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => $this->csrfToken(),
            'guided_create' => '1',
            'form_name' => 'Customer feedback',
            'recipient' => 'feedback@example.com',
            'allowed_origins' => 'https://example.com',
            'require_api_key' => '1',
        ];

        $result = $controller->handle('admin/forms/new');
        $forms = $formRepository->all();
        $formId = (string) array_key_first($forms);

        $this->assertSame(302, $result['status']);
        $this->assertMatchesRegularExpression('/^customer-feedback-[a-f0-9]{6}$/', $formId);
        $this->assertSame('Customer feedback', $forms[$formId]['name']);
        $this->assertSame('none', $forms[$formId]['captcha_provider']);
        $this->assertFalse($forms[$formId]['uploads']['enabled']);
        $this->assertSame([], $forms[$formId]['delivery_channels']);
        $this->assertFalse($forms[$formId]['auto_reply']['enabled']);
    }

    public function testSpamCheckSettingsAreSavedAndShownOnTheEditPage(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository);
        $this->login($controller);
        $controller->handle('admin/forms/new');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => $this->csrfToken(),
            'form_id' => 'spammy',
            'recipient' => 'a@example.com',
            'allowed_origins' => 'https://example.com',
            'honeypot_field' => 'nickname',
            'min_fill_seconds' => '4',
        ];
        $this->assertSame(302, $controller->handle('admin/forms/new')['status']);
        $stored = $formRepository->all()['spammy'];
        $this->assertSame('nickname', $stored['honeypot_field']);
        $this->assertSame(4, $stored['min_fill_seconds']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $editor = $this->makeController(forms: ['spammy' => $stored], formRepository: $formRepository);
        $this->login($editor);
        $page = $editor->handle('admin/forms/spammy/edit');
        $this->assertStringContainsString('name="honeypot_field"', $page['body']);
        $this->assertStringContainsString('value="nickname"', $page['body']);
        $this->assertStringContainsString('name="min_fill_seconds"', $page['body']);
        $this->assertStringContainsString('value="4"', $page['body']);
    }

    public function testNewFormPageDoesNotPreselectDeliveryChannels(): void
    {
        $controller = $this->makeController();
        $this->login($controller);

        $page = $controller->handle('admin/forms/new');

        $this->assertSame(200, $page['status']);
        $this->assertStringNotContainsString('value="discord" checked', $page['body']);
        $this->assertStringNotContainsString('value="slack" checked', $page['body']);
        $this->assertStringNotContainsString('value="telegram" checked', $page['body']);
        $this->assertStringNotContainsString('value="generic" checked', $page['body']);
    }

    public function testNewFormPageSelectsNoCaptchaByDefaultWithoutSettings(): void
    {
        $controller = $this->makeController();
        $this->login($controller);

        $page = $controller->handle('admin/forms/new');

        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('<option value="none" selected', $page['body']);
    }

    public function testFormsPageIncludesSelectedCaptchaSnippet(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "HCAPTCHA_SITE_KEY='hcaptcha-site-key'\n", FILE_APPEND);

        try {
            $controller = $this->makeController(
                forms: [
                    'newsletter' => [
                        'recipient' => 'news@example.com',
                        'captcha_provider' => 'hcaptcha',
                    ],
                ],
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );
            $this->login($controller);

            $page = $controller->handle('admin/forms');

            $this->assertSame(200, $page['status']);
            $this->assertStringContainsString('h-captcha', $page['body']);
            $this->assertStringContainsString('https://js.hcaptcha.com/1/api.js', $page['body']);
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testNewFormPagePostRejectsDuplicateFormId(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository);
        $this->login($controller);

        $controller->handle('admin/forms/new');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'form_id' => 'contact',
            'recipient' => 'hello@example.com',
            'allowed_origins' => 'https://example.com',
            'csrf_token' => $token,
        ];

        $result = $controller->handle('admin/forms/new');

        $this->assertSame(422, $result['status']);
        $this->assertSame([], $formRepository->all());
    }

    public function testNewFormPageRejectsInvalidUploadExtension(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository);
        $this->login($controller);
        $controller->handle('admin/forms/new');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'form_id' => 'newsletter',
            'recipient' => 'news@example.com',
            'allowed_origins' => 'https://example.com',
            'upload_allowed_extensions' => 'tar.gz',
            'csrf_token' => $token,
        ];

        $result = $controller->handle('admin/forms/new');

        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('Allowed file extensions', $result['body']);
        $this->assertSame([], $formRepository->all());
    }

    public function testNewFormPagePostWithoutCsrfTokenReturns419(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $controller = $this->makeController(formRepository: $formRepository);
        $this->login($controller);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'form_id' => 'newsletter',
            'recipient' => 'news@example.com',
            'allowed_origins' => 'https://example.com',
        ];

        $result = $controller->handle('admin/forms/new');

        $this->assertSame(419, $result['status']);
        $this->assertSame([], $formRepository->all());
    }

    public function testFormEditUpdatesStoredForm(): void
    {
        $formRepository = new SqliteFormRepository(':memory:');
        $formRepository->create('newsletter', [
            'recipient' => 'old@example.com',
            'allowed_origins' => ['https://example.com'],
            'subject' => 'Old',
        ]);
        $controller = $this->makeController(
            forms: ['newsletter' => $formRepository->all()['newsletter']],
            formRepository: $formRepository
        );
        $this->login($controller);

        $editPage = $controller->handle('admin/forms/newsletter/edit');
        $this->assertStringNotContainsString('value="discord" checked', $editPage['body']);
        $this->assertStringNotContainsString('value="slack" checked', $editPage['body']);
        $this->assertStringNotContainsString('value="telegram" checked', $editPage['body']);
        $this->assertStringNotContainsString('value="generic" checked', $editPage['body']);
        $this->assertStringContainsString('name="field_rules"', $editPage['body']);
        $this->assertStringContainsString('name="routing_rules"', $editPage['body']);
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'recipient' => 'new@example.com',
            'allowed_origins' => 'https://example.com',
            'subject' => 'New',
            'success_redirect' => '',
            'rate_limit_max' => '5',
            'rate_limit_window' => '10',
            'daily_limit' => '200',
            'require_api_key' => '1',
            'upload_max_file_size_mb' => '12',
            'upload_max_files' => '4',
            'upload_allowed_extensions' => "pdf\nPNG",
            'delivery_channels' => ['discord', 'telegram'],
            'field_rules' => 'topic | choice | required | 50 | Sales, Support',
            'routing_rules' => 'topic | Sales | sales@example.com | discord',
            'csrf_token' => $token,
        ];

        $result = $controller->handle('admin/forms/newsletter/edit');

        $this->assertSame(302, $result['status']);
        $forms = $formRepository->all();
        $this->assertSame('new@example.com', $forms['newsletter']['recipient']);
        $this->assertTrue($forms['newsletter']['require_api_key']);
        $this->assertSame([
            'enabled' => true,
            'max_file_size_mb' => 12,
            'max_files' => 4,
            'allowed_extensions' => ['pdf', 'png'],
        ], $forms['newsletter']['uploads']);
        $this->assertSame(['discord', 'telegram'], $forms['newsletter']['delivery_channels']);
        $this->assertSame('topic | choice | required | 50 | Sales, Support', $forms['newsletter']['field_rules']);
        $this->assertSame('topic | Sales | sales@example.com | discord', $forms['newsletter']['routing_rules']);
        $this->assertArrayNotHasKey('notification_channels', $forms['newsletter']);
    }
}
