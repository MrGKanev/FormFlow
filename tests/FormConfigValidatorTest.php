<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\FormConfigValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FormConfigValidatorTest extends TestCase
{
    public function testNormalizesCaptchaProviderConfig(): void
    {
        $config = FormConfigValidator::normalize('contact', [
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'captcha_provider' => 'turnstile',
        ]);

        $this->assertSame('turnstile', $config['captcha_provider']);
        $this->assertFalse($config['geolocation_enabled']);
        $this->assertSame(['max' => 5, 'window_minutes' => 10], $config['rate_limit_per_ip']);
        $this->assertSame([
            'enabled' => true,
            'max_file_size_mb' => 10,
            'max_files' => 3,
            'allowed_extensions' => [],
        ], $config['uploads']);
    }

    public function testExtraSpamChecksAreOffByDefaultAndNormalizedWhenConfigured(): void
    {
        $base = ['recipient' => 'hello@example.com', 'allowed_origins' => ['https://example.com']];
        $default = FormConfigValidator::normalize('contact', $base);
        $this->assertArrayNotHasKey('honeypot_field', $default);
        $this->assertArrayNotHasKey('min_fill_seconds', $default);

        $config = FormConfigValidator::normalize('contact', $base + ['honeypot_field' => ' nickname ', 'min_fill_seconds' => '4']);
        $this->assertSame('nickname', $config['honeypot_field']);
        $this->assertSame(4, $config['min_fill_seconds']);
        $this->assertSame(600, FormConfigValidator::normalize('contact', $base + ['min_fill_seconds' => 99999])['min_fill_seconds']);
        $this->assertArrayNotHasKey('min_fill_seconds', FormConfigValidator::normalize('contact', $base + ['min_fill_seconds' => -3]));

        [, $admin] = FormConfigValidator::fromAdminInput(['recipient' => 'hello@example.com', 'allowed_origins' => 'https://example.com', 'honeypot_field' => 'nickname', 'min_fill_seconds' => '3'], 'contact');
        $this->assertSame('nickname', $admin['honeypot_field']);
        $this->assertSame(3, $admin['min_fill_seconds']);
    }

    /** @return array<string, array{string}> */
    public static function reservedOrInvalidHoneypotNames(): array
    {
        return ['bad chars' => ['a b'], 'starts with digit' => ['1abc'], 'reserved' => ['_website'], 'timestamp' => ['_ts'], 'captcha' => ['cf-turnstile-response']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedOrInvalidHoneypotNames')]
    public function testRejectsInvalidOrReservedHoneypotNames(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', ['recipient' => 'hello@example.com', 'allowed_origins' => ['https://example.com'], 'honeypot_field' => $name]);
    }

    public function testGeolocationCanBeEnabledAndDisabledInFormSettings(): void
    {
        $input = ['recipient' => 'hello@example.com', 'allowed_origins' => 'https://example.com', 'geolocation_enabled' => '1'];
        [, $enabled] = FormConfigValidator::fromAdminInput($input, 'contact');
        $this->assertTrue(FormConfigValidator::normalize('contact', $enabled)['geolocation_enabled']);
        unset($input['geolocation_enabled']);
        [, $disabled] = FormConfigValidator::fromAdminInput($input, 'contact');
        $this->assertFalse($disabled['geolocation_enabled']);
    }

    public function testNormalizesDeliveryChannels(): void
    {
        $config = FormConfigValidator::normalize('contact', [
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'delivery_channels' => ['slack', 'generic'],
        ]);

        $this->assertSame(['slack', 'generic'], $config['delivery_channels']);
    }

    public function testNormalizesLegacyCaptchaAndNotificationConfig(): void
    {
        $config = FormConfigValidator::normalize('contact', [
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'turnstile' => true,
            'notification_channels' => ['discord', 'generic'],
        ]);

        $this->assertSame('turnstile', $config['captcha_provider']);
        $this->assertSame(['discord', 'generic'], $config['delivery_channels']);
        $this->assertArrayNotHasKey('turnstile', $config);
        $this->assertArrayNotHasKey('notification_channels', $config);
    }

    public function testRejectsInvalidImportedFormConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Recipient must be a valid email address.');

        FormConfigValidator::normalize('contact', [
            'recipient' => 'not-an-email',
            'allowed_origins' => ['https://example.com'],
        ]);
    }

    public function testNormalizesAutoReplyConfiguration(): void
    {
        $config = FormConfigValidator::normalize('contact', [
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'auto_reply' => [
                'enabled' => true,
                'subject' => 'Thanks, {{name}}',
                'body' => 'We received your message.',
            ],
        ]);

        $this->assertSame([
            'enabled' => true,
            'subject' => 'Thanks, {{name}}',
            'body' => 'We received your message.',
        ], $config['auto_reply']);
    }

    public function testEnabledAutoReplyRequiresSubjectAndBody(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Auto-reply subject and message are required');

        FormConfigValidator::normalize('contact', [
            'recipient' => 'hello@example.com',
            'allowed_origins' => ['https://example.com'],
            'auto_reply' => ['enabled' => true],
        ]);
    }

    public function testAllowsApostrophesInNotificationOverrides(): void
    {
        [, $config] = FormConfigValidator::fromAdminInput([
            'form_id' => 'contact',
            'recipient' => 'hello@example.com',
            'allowed_origins' => 'https://example.com',
            'generic_webhook_url' => "https://example.com/o'connor",
        ]);

        $this->assertSame("https://example.com/o'connor", $config['notification_overrides']['generic_webhook_url']);
    }

    public function testRejectsPrivatePerFormWebhookDestination(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Webhook destination is not allowed.');

        FormConfigValidator::fromAdminInput([
            'form_id' => 'contact',
            'recipient' => 'hello@example.com',
            'allowed_origins' => 'https://example.com',
            'generic_webhook_url' => 'http://127.0.0.1/hook',
        ]);
    }
}
