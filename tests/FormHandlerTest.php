<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\FormApiKeyRepositoryInterface;
use formflow\FormHandler;
use formflow\GeoLocation;
use formflow\MailDeliveryWorker;
use formflow\SqliteFormApiKeyRepository;
use formflow\SqliteRateLimiter;
use formflow\SqliteSubmissionRepository;
use formflow\Tests\Fakes\FakeCaptchaVerifier;
use formflow\Tests\Fakes\FakeMailSender;
use formflow\Tests\Fakes\FakeTurnstileVerifier;
use formflow\Tests\Fakes\FakeWebhookNotifier;
use formflow\WebhookNotifierInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FormHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ORIGIN'] = 'https://example.com';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
        unset($_SERVER['HTTP_REFERER']);
        $_POST = [];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        unset(
            $_SERVER['REQUEST_METHOD'],
            $_SERVER['HTTP_ORIGIN'],
            $_SERVER['HTTP_REFERER'],
            $_SERVER['REMOTE_ADDR']
        );
        $_POST = [];
        $_FILES = [];
    }

    /** @param array<string, mixed> $overrides */
    private function contactForm(array $overrides = []): array
    {
        return array_merge([
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'subject' => 'New contact form submission',
            'success_redirect' => 'https://example.com/thank-you',
            'captcha_provider' => 'turnstile',
        ], $overrides);
    }

    private function makeHandler(
        array $forms,
        ?FakeMailSender $mailSender = null,
        ?FakeTurnstileVerifier $turnstile = null,
        ?SqliteSubmissionRepository $repository = null,
        ?SqliteRateLimiter $rateLimiter = null,
        ?FormApiKeyRepositoryInterface $apiKeys = null,
        string $uploadDirectory = '',
        ?WebhookNotifierInterface $webhookNotifier = null,
        ?FakeCaptchaVerifier $captchaVerifier = null,
        bool $deferMail = false,
        ?GeoLocation $geoLocation = null
    ): FormHandler {
        return new FormHandler(
            $forms,
            $mailSender ?? new FakeMailSender(),
            $repository ?? new SqliteSubmissionRepository(':memory:'),
            $turnstile ?? new FakeTurnstileVerifier(true),
            $rateLimiter ?? new SqliteRateLimiter(':memory:'),
            'test-secret',
            $apiKeys ?? new SqliteFormApiKeyRepository(':memory:'),
            $webhookNotifier,
            $uploadDirectory,
            $captchaVerifier,
            null,
            $deferMail,
            $geoLocation
        );
    }

    public function testSubmissionStoresLocationWithoutStoringRawIp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '81.2.69.160';
        $_POST = ['email' => 'ada@example.com'];
        $repository = new SqliteSubmissionRepository(':memory:');
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none', 'geolocation_enabled' => true])],
            repository: $repository,
            geoLocation: new GeoLocation(__DIR__ . '/Fixtures/GeoIP2-City-Test.mmdb')
        );

        $this->assertSame(200, $handler->handle('contact')['status']);
        $row = $repository->find(1);
        $this->assertSame('United Kingdom', $row['geo_country']);
        $this->assertSame('London', $row['geo_city']);
        $this->assertNotSame('81.2.69.160', $row['ip_hash']);
        $this->assertStringNotContainsString('81.2.69.160', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function testLocationIsOffByDefaultEvenWithDatabaseInstalled(): void
    {
        $_SERVER['REMOTE_ADDR'] = '81.2.69.160';
        $_POST = ['email' => 'ada@example.com'];
        $repository = new SqliteSubmissionRepository(':memory:');
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none'])],
            repository: $repository,
            geoLocation: new GeoLocation(__DIR__ . '/Fixtures/GeoIP2-City-Test.mmdb')
        );
        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertNull($repository->find(1)['geo_country']);
        $this->assertNull($repository->find(1)['geo_city']);
    }

    public function testValidationRejectsInvalidChoiceBeforeSavingOrSending(): void
    {
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Other'];
        $repository = new SqliteSubmissionRepository(':memory:');
        $sender = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'field_rules' => "topic | choice | required | 50 | Sales, Support",
        ])], $sender, repository: $repository);
        try {
            $handler->handle('contact');
            self::fail('Expected invalid choice to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('topic', $exception->getMessage());
        }
        self::assertNull($repository->find(1));
        self::assertSame([], $sender->sentMessages);
    }

    public function testConditionalRoutingSurvivesConfigurationChangesInQueue(): void
    {
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Sales'];
        $repository = new SqliteSubmissionRepository(':memory:');
        $sender = new FakeMailSender();
        $notifier = new FakeWebhookNotifier();
        $config = $this->contactForm([
            'captcha_provider' => 'none',
            'field_rules' => "topic | choice | required | 50 | Sales, Support",
            'routing_rules' => "topic | Sales | sales@example.com | slack",
            'delivery_channels' => ['discord'],
        ]);
        $handler = $this->makeHandler(['contact' => $config], $sender, repository: $repository, webhookNotifier: $notifier, deferMail: true);
        self::assertSame(200, $handler->handle('contact')['status']);
        self::assertSame(['slack'], $notifier->notifications[0]['channels']);
        self::assertSame('sales@example.com', $repository->find(1)['delivery_recipient']);
        $config['recipient'] = 'changed@example.com';
        $config['routing_rules'] = '';
        self::assertSame(1, (new MailDeliveryWorker(['contact' => $config], $sender, $repository))->process()['sent']);
        self::assertSame('sales@example.com', $sender->sentMessages[0]['recipient']);
    }

    public function testExplicitDisallowedOriginCannotUseAllowedReferer(): void
    {
        $_SERVER['HTTP_ORIGIN'] = 'https://attacker.example';
        $_SERVER['HTTP_REFERER'] = 'https://example.com/contact';
        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Origin is not allowed.');
        $handler->handle('contact');
    }

    public function testMissingClientIpStillAllowsSubmission(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        $_POST = ['email' => 'ada@example.com'];
        $handler = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none'])]);

        $this->assertSame(200, $handler->handle('contact')['status']);
    }

    public function testRateLimitedUploadDoesNotLeaveAnOrphanedFile(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, 'Plain text attachment');
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = ['attachment' => [
            'name' => 'document.txt',
            'tmp_name' => $source,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($source),
        ]];
        $repository = new SqliteSubmissionRepository(':memory:');
        $mail = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'rate_limit_per_ip' => ['max' => 1, 'window_minutes' => 10],
            'uploads' => ['allowed_extensions' => ['txt']],
        ])], $mail, repository: $repository, uploadDirectory: $directory);

        try {
            // Exhaust the budget without uploading, then attempt an upload.
            $upload = $_FILES;
            $_FILES = [];
            $this->assertSame(200, $handler->handle('contact')['status']);
            $_FILES = $upload;
            $this->assertSame(429, $handler->handle('contact')['status']);
            $this->assertSame([], glob($directory . '/*') ?: []);
            $this->assertNull($repository->find(2));
            $this->assertCount(1, $mail->sentMessages);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function testSuccessfulSubmissionSendsPersonalizedAutoReply(): void
    {
        $_POST = ['email' => 'ada@example.com', 'name' => 'Ada'];
        $mail = new FakeMailSender();
        $handler = $this->makeHandler([
            'contact' => $this->contactForm([
                'captcha_provider' => 'none',
                'auto_reply' => [
                    'enabled' => true,
                    'subject' => 'Thanks, {{name}}',
                    'body' => 'We received your message for {{form_id}}.',
                ],
            ]),
        ], $mail);

        $response = $handler->handle('contact');

        $this->assertSame(200, $response['status']);
        $this->assertCount(1, $mail->autoReplies);
        $this->assertSame('ada@example.com', $mail->autoReplies[0]['recipient']);
        $this->assertSame('Thanks, Ada', $mail->autoReplies[0]['subject']);
        $this->assertSame('We received your message for contact.', $mail->autoReplies[0]['body']);
    }

    public function testUploadPolicyRejectsDisallowedFileExtension(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachment' => [
                'name' => 'payload.exe',
                'tmp_name' => '',
                'error' => UPLOAD_ERR_OK,
                'size' => 1,
            ],
        ];
        $handler = $this->makeHandler([
            'contact' => $this->contactForm([
                'uploads' => [
                    'max_file_size_mb' => 2,
                    'max_files' => 1,
                    'allowed_extensions' => ['pdf'],
                ],
            ]),
        ], uploadDirectory: $directory);

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('unsupported file type');
            $handler->handle('contact');
        } finally {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testUploadPolicyStoresAnAllowedFile(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n");
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachment' => [
                'name' => 'document.PDF',
                'tmp_name' => $source,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($source),
            ],
        ];
        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none', 'uploads' => ['allowed_extensions' => ['pdf']]])],
            $mailSender,
            null,
            $repository,
            null,
            null,
            $directory
        );

        try {
            $result = $handler->handle('contact');

            $this->assertSame(200, $result['status']);
            $this->assertCount(1, $mailSender->sentMessages);
            $this->assertStringContainsString('document.PDF', $mailSender->sentMessages[0]['fields']['attachment']);
            $this->assertCount(1, glob($directory . '/*') ?: []);
            $payload = json_decode((string) $repository->find(1)['payload'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('attachment', $payload);
            $this->assertSame('upload', $payload['attachment']['type']);
            $this->assertSame('document.PDF', $payload['attachment']['original_name']);
            $this->assertNotSame('', $payload['attachment']['stored_name']);
            $this->assertSame(basename((string) $payload['attachment']['stored_name']), $payload['attachment']['stored_name']);
            $this->assertArrayNotHasKey('relative_path', $payload['attachment']);
            $this->assertArrayNotHasKey('path', $payload['attachment']);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function testFailedCaptchaRemovesAStoredUpload(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n");
        $_POST = [
            'email' => 'ada@example.com',
            'cf-turnstile-response' => 'bad-token',
        ];
        $_FILES = [
            'attachment' => [
                'name' => 'document.pdf',
                'tmp_name' => $source,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($source),
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['uploads' => ['allowed_extensions' => ['pdf']]])],
            turnstile: new FakeTurnstileVerifier(false),
            uploadDirectory: $directory
        );

        try {
            $result = $handler->handle('contact');

            $this->assertSame(422, $result['status']);
            $this->assertSame([], glob($directory . '/*') ?: []);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function testInvalidEmailRemovesAStoredUpload(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n");
        $_POST = ['email' => 'not-an-email'];
        $_FILES = [
            'attachment' => [
                'name' => 'document.pdf',
                'tmp_name' => $source,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($source),
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm([
                'captcha_provider' => 'none',
                'uploads' => ['allowed_extensions' => ['pdf']],
            ])],
            uploadDirectory: $directory
        );

        try {
            $handler->handle('contact');
            $this->fail('Expected an invalid email exception.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The email field is invalid.', $exception->getMessage());
            $this->assertSame([], glob($directory . '/*') ?: []);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function testUploadPolicyRejectsDangerousExtensionWithoutAllowList(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachment' => [
                'name' => 'shell.php',
                'tmp_name' => '',
                'error' => UPLOAD_ERR_OK,
                'size' => 1,
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none'])],
            uploadDirectory: $directory
        );

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('unsupported file type');
            $handler->handle('contact');
        } finally {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testUploadPolicyRejectsKnownExtensionWithWrongMimeType(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, 'plain text, not a pdf');
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachment' => [
                'name' => 'document.pdf',
                'tmp_name' => $source,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($source),
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none', 'uploads' => ['allowed_extensions' => ['pdf']]])],
            uploadDirectory: $directory
        );

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('unsupported MIME type');
            $handler->handle('contact');
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testUploadPolicyRejectsTooManyFilesBeforeStoringAnyFile(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $first = tempnam(sys_get_temp_dir(), 'formflow-source-');
        $second = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($first);
        self::assertNotFalse($second);
        file_put_contents($first, 'first');
        file_put_contents($second, 'second');
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachments' => [
                'name' => ['first.pdf', 'second.pdf'],
                'tmp_name' => [$first, $second],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
                'size' => [filesize($first), filesize($second)],
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['uploads' => ['max_files' => 1, 'allowed_extensions' => ['pdf']]])],
            uploadDirectory: $directory
        );

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Too many files were uploaded.');
            $handler->handle('contact');
        } finally {
            $this->assertSame([], glob($directory . '/*') ?: []);
            if (is_dir($directory)) {
                rmdir($directory);
            }
            if (is_file($first)) {
                unlink($first);
            }
            if (is_file($second)) {
                unlink($second);
            }
        }
    }

    public function testUploadPolicyRejectsFilesAboveTheConfiguredSize(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-upload-' . bin2hex(random_bytes(6));
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = [
            'attachment' => [
                'name' => 'document.pdf',
                'tmp_name' => '',
                'error' => UPLOAD_ERR_OK,
                'size' => 1024 * 1024 + 1,
            ],
        ];
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['uploads' => ['max_file_size_mb' => 1]])],
            uploadDirectory: $directory
        );

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('is too large');
            $handler->handle('contact');
        } finally {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testPassesSelectedDeliveryChannelsToWebhookNotifier(): void
    {
        $_POST = ['email' => 'ada@example.com'];
        $notifier = new FakeWebhookNotifier();
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none', 'delivery_channels' => ['slack']])],
            webhookNotifier: $notifier
        );

        $handler->handle('contact');

        $this->assertSame(['slack'], $notifier->notifications[0]['channels']);
    }

    public function testPassesPerFormDeliveryOverridesToWebhookNotifier(): void
    {
        $_POST = ['email' => 'ada@example.com'];
        $notifier = new FakeWebhookNotifier();
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm([
                'captcha_provider' => 'none',
                'delivery_channels' => ['slack'],
                'notification_overrides' => [
                    'slack_webhook_url' => 'https://93.184.216.34/form-specific',
                ],
            ])],
            webhookNotifier: $notifier
        );

        $handler->handle('contact');

        $this->assertSame([
            'slack_webhook_url' => 'https://93.184.216.34/form-specific',
        ], $notifier->notifications[0]['overrides']);
    }

    public function testPassesNullChannelsWhenNoDeliveryChannelsAreConfigured(): void
    {
        $_POST = ['email' => 'ada@example.com'];
        $notifier = new FakeWebhookNotifier();
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none'])],
            webhookNotifier: $notifier
        );

        $handler->handle('contact');

        $this->assertSame([], $notifier->notifications[0]['channels']);
    }

    public function testUnknownFormReturns404(): void
    {
        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $result = $handler->handle('missing-form');

        $this->assertSame(404, $result['status']);
        $this->assertFalse($result['body']['success']);
    }

    public function testNonPostMethodReturns405(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $result = $handler->handle('contact');

        $this->assertSame(405, $result['status']);
    }

    public function testDisallowedOriginThrowsInvalidArgumentException(): void
    {
        $_SERVER['HTTP_ORIGIN'] = 'https://evil.example';

        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Origin is not allowed.');

        $handler->handle('contact');
    }

    public function testHoneypotFieldReturnsFakeSuccessAndLogsBlockedHoneypot(): void
    {
        $_POST = [
            'name' => 'Bot',
            'email' => 'bot@example.com',
            'message' => 'spam',
            '_website' => 'http://spam.example',
        ];

        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            $mailSender,
            null,
            $repository
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['body']['success']);
        $this->assertSame([], $mailSender->sentMessages);

        $row = $repository->find(1);
        $this->assertSame('blocked_honeypot', $row['status']);
    }

    public function testConfiguredHoneypotFieldBlocksSilentlyAndStaysOutOfPayload(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $sender = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none', 'honeypot_field' => 'nickname'])], $sender, repository: $repository);

        $_POST = ['email' => 'bot@example.com', 'message' => 'spam', 'nickname' => 'filled by bot'];
        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertSame([], $sender->sentMessages);
        $this->assertSame('blocked_honeypot', $repository->find(1)['status']);

        $_POST = ['email' => 'ada@example.com', 'message' => 'Hello', 'nickname' => ''];
        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertCount(1, $sender->sentMessages);
        $this->assertArrayNotHasKey('nickname', $sender->sentMessages[0]['fields']);
        $this->assertStringNotContainsString('nickname', $repository->find(2)['payload']);
    }

    public function testMinimumFillTimeBlocksBotsAndWarnsFastHumans(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $sender = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none', 'min_fill_seconds' => 5])], $sender, repository: $repository);
        $post = ['email' => 'ada@example.com', 'message' => 'Hello'];

        // A missing or malformed stamp looks like a bot: silent fake success, logged.
        foreach ([[], ['_ts' => 'abc']] as $extra) {
            $_POST = $post + $extra;
            $this->assertSame(200, $handler->handle('contact')['status']);
        }
        $this->assertSame(2, $repository->count('contact', 'blocked_spam'));
        // A real but too recent (or future) stamp may be a fast human: visible error, nothing stored.
        foreach ([(string) time(), (string) (time() + 3600)] as $stamp) {
            $_POST = $post + ['_ts' => $stamp];
            $result = $handler->handle('contact');
            $this->assertSame(422, $result['status']);
            $this->assertFalse($result['body']['success']);
        }
        $this->assertSame([], $sender->sentMessages);
        $this->assertSame(2, $repository->count('contact', null));

        $_POST = $post + ['_ts' => (string) (time() - 30)];
        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertCount(1, $sender->sentMessages);
        $this->assertArrayNotHasKey('_ts', $sender->sentMessages[0]['fields']);
    }

    public function testFillTimeIsNotCheckedByDefault(): void
    {
        $sender = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none'])], $sender);
        $_POST = ['email' => 'ada@example.com', 'message' => 'Hello', '_ts' => (string) time()];

        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertCount(1, $sender->sentMessages);
        $this->assertArrayNotHasKey('_ts', $sender->sentMessages[0]['fields']);
    }

    public function testBlockedLogBudgetIsSharedAcrossSpamTypesAndDoesNotConsumeDeliveryQuota(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $limiter = new SqliteRateLimiter(':memory:');
        $sender = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'blocked_patterns' => ['viagra'],
            'daily_limit' => 1,
        ])], $sender, repository: $repository, rateLimiter: $limiter);

        for ($i = 0; $i < 202; $i++) {
            // Alternating types and IPs must not bypass the form-wide budget.
            $_SERVER['REMOTE_ADDR'] = '198.51.100.' . (($i % 200) + 1);
            $_POST = $i % 2 === 0
                ? ['name' => 'Bot', '_website' => 'https://spam.example']
                : ['email' => 'bot@example.com', 'message' => 'viagra'];
            self::assertSame(200, $handler->handle('contact')['status']);
        }

        self::assertSame(100, $repository->count('contact', 'blocked_honeypot'));
        self::assertSame(100, $repository->count('contact', 'blocked_spam'));
        self::assertSame(0, $limiter->countRecentHitsForForm('contact', 1440));
        $_POST = ['email' => 'ada@example.com', 'message' => 'Hello'];
        self::assertSame(200, $handler->handle('contact')['status']);
        self::assertCount(1, $sender->sentMessages);
        self::assertSame(1, $limiter->countRecentHitsForForm('contact', 1440));
    }

    public function testInvalidEmailThrowsInvalidArgumentException(): void
    {
        $_POST = ['name' => 'Ada', 'email' => 'not-an-email', 'message' => 'Hello'];

        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The email field is invalid.');

        $handler->handle('contact');
    }

    public function testFailedTurnstileReturns422(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'bad-token',
        ];

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            null,
            new FakeTurnstileVerifier(false)
        );

        $result = $handler->handle('contact');

        $this->assertSame(422, $result['status']);
        $this->assertFalse($result['body']['success']);
    }

    public function testConfiguredCaptchaProviderUsesMatchingResponseField(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'h-captcha-response' => 'hcaptcha-token',
        ];

        $mailSender = new FakeMailSender();
        $captchaVerifier = new FakeCaptchaVerifier(true);
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'hcaptcha'])],
            $mailSender,
            captchaVerifier: $captchaVerifier
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertSame([
            'provider' => 'hcaptcha',
            'token' => 'hcaptcha-token',
            'remote_ip' => '198.51.100.10',
        ], $captchaVerifier->verifications[0]);
        $this->assertArrayNotHasKey('h-captcha-response', $mailSender->sentMessages[0]['fields']);
    }

    public function testConfiguredCaptchaProviderRejectsFailedVerification(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'g-recaptcha-response' => 'recaptcha-token',
        ];

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'recaptcha'])],
            captchaVerifier: new FakeCaptchaVerifier(false)
        );

        $result = $handler->handle('contact');

        $this->assertSame(422, $result['status']);
        $this->assertSame('CAPTCHA validation failed.', $result['body']['message']);
    }

    public function testSuccessfulSubmissionSendsEmailAndStoresSent(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            $mailSender,
            new FakeTurnstileVerifier(true),
            $repository
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['body']['success']);
        $this->assertSame('https://example.com/thank-you', $result['redirect']);
        $this->assertCount(1, $mailSender->sentMessages);
        $this->assertSame('hello@example.com', $mailSender->sentMessages[0]['recipient']);

        $row = $repository->find(1);
        $this->assertSame('sent', $row['status']);
    }

    public function testSubmissionAcceptsAllUserFields(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'project_type' => 'Migration',
            'preferred_date' => '2026-08-01',
            '_key' => 'secret',
            'cf-turnstile-response' => 'good-token',
            '_website' => '',
        ];

        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            $mailSender,
            new FakeTurnstileVerifier(true),
            $repository
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertSame([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'project_type' => 'Migration',
            'preferred_date' => '2026-08-01',
        ], $mailSender->sentMessages[0]['fields']);

        $row = $repository->find(1);
        $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($mailSender->sentMessages[0]['fields'], $payload);
    }

    public function testQueuedMailModeStoresPendingSubmissionWithoutSendingImmediately(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            $mailSender,
            new FakeTurnstileVerifier(true),
            $repository,
            deferMail: true
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertSame('Submission accepted.', $result['body']['message']);
        $this->assertSame([], $mailSender->sentMessages);
        $this->assertSame('pending_mail', $repository->find(1)['status']);
    }

    public function testSuccessfulMailIsNotQueuedForRetryWhenSentStatusCannotBeStored(): void
    {
        $_POST = ['name' => 'Ada', 'email' => 'ada@example.com'];
        $repository = new SqliteSubmissionRepository(':memory:');
        (new \ReflectionProperty($repository, 'pdo'))->getValue($repository)->exec(
            "CREATE TRIGGER reject_sent_status BEFORE UPDATE OF status ON submissions
             WHEN NEW.status = 'sent' BEGIN SELECT RAISE(ABORT, 'Sent status write failed.'); END"
        );
        $mail = new FakeMailSender();
        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['captcha_provider' => 'none'])],
            $mail,
            repository: $repository
        );

        try {
            $handler->handle('contact');
            $this->fail('Expected a sent status storage failure.');
        } catch (\PDOException $exception) {
            $this->assertStringContainsString('Sent status write failed.', $exception->getMessage());
        }

        $this->assertCount(1, $mail->sentMessages);
        $this->assertSame('received', $repository->find(1)['status']);
        $this->assertNull($repository->find(1)['error_message']);
        $this->assertSame([], $repository->findDueMail());
    }

    public function testMailFailureMarksSubmissionFailedAndThrows(): void
    {
        $_POST = ['name' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hello'];

        $mailSender = new FakeMailSender();
        $mailSender->shouldThrow = true;

        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            $mailSender,
            new FakeTurnstileVerifier(true),
            $repository
        );

        $this->expectException(RuntimeException::class);

        try {
            $handler->handle('contact');
        } finally {
            $row = $repository->find(1);
            $this->assertSame('failed', $row['status']);
            $this->assertSame('Simulated SMTP failure.', $row['error_message']);
            $this->assertSame(1, $row['mail_attempts']);
            $this->assertSame(1, $row['mail_retryable']);
            $this->assertNotNull($row['mail_next_attempt_at']);
            $this->assertGreaterThan(time(), strtotime($row['mail_next_attempt_at']));
        }
    }

    public function testNoGeneratedApiKeyAllowsSubmission(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $handler = $this->makeHandler(['contact' => $this->contactForm()]);

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
    }

    public function testRequiredApiKeyFailsWhenNoKeyHasBeenGenerated(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $handler = $this->makeHandler([
            'contact' => $this->contactForm(['require_api_key' => true]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('API key is required.');

        $handler->handle('contact');
    }

    public function testApiKeyMismatchThrowsInvalidArgumentException(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            '_key' => 'wrong-key',
        ];

        $apiKeys = new SqliteFormApiKeyRepository(':memory:');
        $apiKeys->regenerate('contact');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            null,
            null,
            null,
            null,
            $apiKeys
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid API key.');

        $handler->handle('contact');
    }

    public function testApiKeyMatchAllowsSubmission(): void
    {
        $apiKeys = new SqliteFormApiKeyRepository(':memory:');
        $correctKey = $apiKeys->regenerate('contact');

        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            '_key' => $correctKey,
            'cf-turnstile-response' => 'good-token',
        ];

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm()],
            null,
            null,
            null,
            null,
            $apiKeys
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
    }

    public function testSpamFilterMatchReturnsFakeSuccessAndLogsBlockedSpam(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Buy cheap viagra now',
        ];

        $mailSender = new FakeMailSender();
        $repository = new SqliteSubmissionRepository(':memory:');

        $handler = $this->makeHandler(
            ['contact' => $this->contactForm(['blocked_patterns' => ['viagra']])],
            $mailSender,
            null,
            $repository
        );

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
        $this->assertSame([], $mailSender->sentMessages);

        $row = $repository->find(1);
        $this->assertSame('blocked_spam', $row['status']);
    }

    public function testRateLimitPerIpExceededReturns429(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $rateLimiter = new SqliteRateLimiter(':memory:');
        $form = $this->contactForm([
            'rate_limit_per_ip' => ['max' => 2, 'window_minutes' => 10],
        ]);

        $handler = $this->makeHandler(
            ['contact' => $form],
            null,
            new FakeTurnstileVerifier(true),
            new SqliteSubmissionRepository(':memory:'),
            $rateLimiter
        );

        $handler->handle('contact');
        $handler->handle('contact');
        $result = $handler->handle('contact');

        $this->assertSame(429, $result['status']);
    }

    public function testDailyLimitExceededReturns429(): void
    {
        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            'cf-turnstile-response' => 'good-token',
        ];

        $rateLimiter = new SqliteRateLimiter(':memory:');
        $form = $this->contactForm([
            'rate_limit_per_ip' => ['max' => 1000, 'window_minutes' => 10],
            'daily_limit' => 1,
        ]);

        $handler = $this->makeHandler(
            ['contact' => $form],
            null,
            new FakeTurnstileVerifier(true),
            new SqliteSubmissionRepository(':memory:'),
            $rateLimiter
        );

        $handler->handle('contact');

        $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
        $result = $handler->handle('contact');

        $this->assertSame(429, $result['status']);
    }

    public function testInvalidApiKeyAttemptsDoNotConsumeTheSharedDailyLimit(): void
    {
        $apiKeys = new SqliteFormApiKeyRepository(':memory:');
        $correctKey = $apiKeys->regenerate('contact');

        $rateLimiter = new SqliteRateLimiter(':memory:');
        $form = $this->contactForm([
            'require_api_key' => true,
            'rate_limit_per_ip' => ['max' => 1000, 'window_minutes' => 10],
            'daily_limit' => 1,
        ]);

        $handler = $this->makeHandler(
            ['contact' => $form],
            null,
            new FakeTurnstileVerifier(true),
            new SqliteSubmissionRepository(':memory:'),
            $rateLimiter,
            $apiKeys
        );

        // A flood of requests with a wrong/missing API key must be rejected on the
        // cheap key comparison alone, without ever touching the shared daily quota.
        for ($i = 0; $i < 5; $i++) {
            $_POST = [
                'name' => 'Bot',
                'email' => 'bot@example.com',
                'message' => 'Hello',
                '_key' => 'wrong-key',
                'cf-turnstile-response' => 'good-token',
            ];

            try {
                $handler->handle('contact');
                $this->fail('Expected an InvalidArgumentException for a wrong API key.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Invalid API key.', $exception->getMessage());
            }
        }

        $_POST = [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
            '_key' => $correctKey,
            'cf-turnstile-response' => 'good-token',
        ];

        $result = $handler->handle('contact');

        $this->assertSame(200, $result['status']);
    }

    public function testFailedCaptchaAttemptsDoNotConsumeTheSharedDailyLimit(): void
    {
        $rateLimiter = new SqliteRateLimiter(':memory:');
        $form = $this->contactForm([
            'rate_limit_per_ip' => ['max' => 1000, 'window_minutes' => 10],
            'daily_limit' => 1,
        ]);
        $_POST = ['email' => 'ada@example.com', 'cf-turnstile-response' => 'bad-token'];

        $failedCaptchaHandler = $this->makeHandler(
            ['contact' => $form],
            turnstile: new FakeTurnstileVerifier(false),
            rateLimiter: $rateLimiter
        );
        $this->assertSame(422, $failedCaptchaHandler->handle('contact')['status']);

        $_POST['cf-turnstile-response'] = 'good-token';
        $validHandler = $this->makeHandler(
            ['contact' => $form],
            turnstile: new FakeTurnstileVerifier(true),
            rateLimiter: $rateLimiter
        );

        $this->assertSame(200, $validHandler->handle('contact')['status']);
    }

    public function testRejectsMoreThanOneHundredTextFields(): void
    {
        $_POST = ['email' => 'ada@example.com'];
        for ($i = 0; $i < 100; $i++) {
            $_POST['field_' . $i] = 'value';
        }

        $handler = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none'])]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Too many form fields.');
        $handler->handle('contact');
    }

    public function testApiKeyRotationRejectsOldKeyWithoutSavingOrSending(): void
    {
        $keys = new SqliteFormApiKeyRepository(':memory:');
        $old = $keys->regenerate('contact');
        $repository = new SqliteSubmissionRepository(':memory:');
        $mail = new FakeMailSender();
        $handler = $this->makeHandler(['contact' => $this->contactForm(['require_api_key' => true, 'captcha_provider' => 'none'])], mailSender: $mail, repository: $repository, apiKeys: $keys);
        $new = $keys->regenerate('contact');
        $_POST = ['email' => 'ada@example.com', '_key' => $old];
        try {
            $handler->handle('contact');
            self::fail('The rotated key must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid API key.', $exception->getMessage());
        }
        self::assertSame(0, $repository->count(null, null));
        self::assertSame([], $mail->sentMessages);
        $_POST['_key'] = $new;
        self::assertSame(200, $handler->handle('contact')->status);
        self::assertSame(1, $repository->count(null, null));
        self::assertCount(1, $mail->sentMessages);
        self::assertArrayNotHasKey('_key', json_decode($repository->find(1)['payload'], true));
    }

    public function testApiKeyForAnotherFormCannotAuthorizeSubmission(): void
    {
        $keys = new SqliteFormApiKeyRepository(':memory:');
        $contactKey = $keys->regenerate('contact');
        $supportKey = $keys->regenerate('support');
        $repository = new SqliteSubmissionRepository(':memory:');
        $mail = new FakeMailSender();
        $config = $this->contactForm(['require_api_key' => true, 'captcha_provider' => 'none']);
        $handler = $this->makeHandler(['contact' => $config, 'support' => $config], mailSender: $mail, repository: $repository, apiKeys: $keys);
        $_POST = ['email' => 'ada@example.com', '_key' => $contactKey];
        try {
            $handler->handle('support');
            self::fail('Keys must be scoped to their form.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid API key.', $exception->getMessage());
        }
        self::assertSame(0, $repository->count(null, null));
        self::assertSame([], $mail->sentMessages);
        $_POST['_key'] = $supportKey;
        self::assertSame(200, $handler->handle('support')->status);
        self::assertSame('support', $repository->find(1)['form_id']);
        self::assertCount(1, $mail->sentMessages);
    }
    public function testFieldRulesGiveNoFeedbackUntilSpamCaptchaAndRateLimitPass(): void
    {
        $form = $this->contactForm(['field_rules' => 'topic | choice | required | 20 | Sales']);

        // A failed CAPTCHA wins over validation, so bots learn nothing about the rules.
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Wrong'];
        $result = $this->makeHandler(['contact' => $form], turnstile: new FakeTurnstileVerifier(false))->handle('contact');
        $this->assertSame(422, $result['status']);
        $this->assertSame('CAPTCHA validation failed.', $result['body']['message']);

        // Spam is swallowed silently even when the fields would also be invalid.
        $_POST = ['email' => 'ada@example.com', 'topic' => 'viagra'];
        $spam = $this->makeHandler(['contact' => $this->contactForm(['captcha_provider' => 'none', 'blocked_patterns' => ['viagra'], 'field_rules' => 'topic | choice | required | 20 | Sales'])])->handle('contact');
        $this->assertSame(200, $spam['status']);

        // The honeypot never reaches validation.
        $_POST = ['_website' => 'bot', 'topic' => 'Wrong'];
        $this->assertSame(200, $this->makeHandler(['contact' => $form])->handle('contact')['status']);
    }

    public function testRateLimitIsAppliedBeforeFieldValidation(): void
    {
        $form = $this->contactForm([
            'captcha_provider' => 'none',
            'field_rules' => 'topic | choice | required | 20 | Sales',
            'rate_limit_per_ip' => ['max' => 1, 'window_minutes' => 10],
        ]);
        $handler = $this->makeHandler(['contact' => $form]);
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Sales'];
        $this->assertSame(200, $handler->handle('contact')['status']);

        $_POST['topic'] = 'Wrong';
        $this->assertSame(429, $handler->handle('contact')['status']);
    }

    public function testInvalidSubmissionRemovesUploadsAlreadyStored(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-rules-upload-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, 'Plain text attachment');
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Wrong'];
        $_FILES = ['attachment' => ['name' => 'document.txt', 'tmp_name' => $source, 'error' => UPLOAD_ERR_OK, 'size' => filesize($source)]];
        $repository = new SqliteSubmissionRepository(':memory:');
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'uploads' => ['allowed_extensions' => ['txt']],
            'field_rules' => 'topic | choice | required | 20 | Sales',
        ])], repository: $repository, uploadDirectory: $directory);

        try {
            try {
                $handler->handle('contact');
                self::fail('The invalid choice must be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertSame([], glob($directory . '/*') ?: []);
                $this->assertNull($repository->find(1));
            }
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            is_dir($directory) && rmdir($directory);
            is_file($source) && unlink($source);
        }
    }

    public function testRequiredRuleIsSatisfiedByAnUploadedFile(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-rules-required-' . bin2hex(random_bytes(6));
        $source = tempnam(sys_get_temp_dir(), 'formflow-source-');
        self::assertNotFalse($source);
        file_put_contents($source, 'Plain text attachment');
        $_POST = ['email' => 'ada@example.com'];
        $_FILES = ['attachment' => ['name' => 'document.txt', 'tmp_name' => $source, 'error' => UPLOAD_ERR_OK, 'size' => filesize($source)]];
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'uploads' => ['allowed_extensions' => ['txt']],
            'field_rules' => 'attachment | text | required | 100 |',
        ])], uploadDirectory: $directory);

        try {
            $this->assertSame(200, $handler->handle('contact')['status']);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            is_dir($directory) && rmdir($directory);
            is_file($source) && unlink($source);
        }
    }

    public function testRoutingMatchesCaseInsensitivelyAndNoneDisablesChannels(): void
    {
        $_POST = ['email' => 'ada@example.com', 'topic' => 'sales'];
        $sender = new FakeMailSender();
        $notifier = new FakeWebhookNotifier();
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'delivery_channels' => ['discord'],
            'routing_rules' => 'topic | Sales | sales@example.com | none',
        ])], $sender, webhookNotifier: $notifier);

        $this->assertSame(200, $handler->handle('contact')['status']);
        $this->assertSame('sales@example.com', $sender->sentMessages[0]['recipient']);
        $this->assertSame([], $notifier->notifications[0]['channels']);
    }

    public function testUnmatchedRoutingFallsBackToFormRecipientAndChannels(): void
    {
        $_POST = ['email' => 'ada@example.com', 'topic' => 'Other'];
        $sender = new FakeMailSender();
        $notifier = new FakeWebhookNotifier();
        $handler = $this->makeHandler(['contact' => $this->contactForm([
            'captcha_provider' => 'none',
            'delivery_channels' => ['discord'],
            'routing_rules' => 'topic | Sales | sales@example.com | slack',
        ])], $sender, webhookNotifier: $notifier);

        $handler->handle('contact');
        $this->assertSame('hello@example.com', $sender->sentMessages[0]['recipient']);
        $this->assertSame(['discord'], $notifier->notifications[0]['channels']);
    }
}
