<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\FormConfigValidator;
use InvalidArgumentException;

final class AdminConfigTransferService
{
    /** Credentials never leave the server in an export; imports keep the current values. */
    private const SECRET_SETTINGS = [
        'mailer_dsn', 'smtp_password', 'turnstile_secret', 'hcaptcha_secret', 'recaptcha_secret',
        'friendly_captcha_api_key', 'discord_webhook_url', 'slack_webhook_url', 'generic_webhook_url',
        'telegram_bot_token', 'ip_hash_secret', 'admin_totp_secret', 'recovery_token_hash',
        'recovery_token_expires_at',
    ];

    public function __construct(private readonly AdminSettingsService $settingsService)
    {
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, array<string, mixed>> $forms
     * @param array<string, mixed> $security
     * @return array{settings: array<string, mixed>, forms: array<string, array<string, mixed>>, security: array<string, mixed>}
     */
    public function exportData(array $settings, array $forms, array $security): array
    {
        foreach ($forms as $formId => $config) {
            unset($forms[$formId]['notification_overrides']);
        }

        return [
            'settings' => array_diff_key($settings, array_flip(self::SECRET_SETTINGS)),
            'forms' => $forms,
            'security' => $security,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $currentSettings
     * @param array<string, mixed> $currentSecurity
     * @return array{settings: array<string, mixed>|null, security: array{blocked_ips: list<string>, trusted_proxies: list<string>, trusted_ip_headers: list<string>}|null, forms: array<string, array<string, mixed>>}
     */
    public function prepareImport(array $data, array $currentSettings, array $currentSecurity): array
    {
        $settingsToWrite = null;
        $securityToWrite = null;
        $formsToWrite = [];

        if (isset($data['settings']) && is_array($data['settings'])) {
            $settingsToWrite = $this->settingsService->settingsFromInput(array_merge($currentSettings, $data['settings']));
        }

        if (isset($data['security']) && is_array($data['security'])) {
            $securityToWrite = $this->settingsService->securityFromConfig(array_merge($currentSecurity, $data['security']));
        }

        if (isset($data['forms']) && is_array($data['forms'])) {
            foreach ($data['forms'] as $formId => $config) {
                if (is_string($formId) && is_array($config)) {
                    $formsToWrite[$formId] = FormConfigValidator::normalize($formId, $config);
                    continue;
                }

                throw new InvalidArgumentException('Imported forms must be keyed by valid form IDs.');
            }
        }

        return [
            'settings' => $settingsToWrite,
            'security' => $securityToWrite,
            'forms' => $formsToWrite,
        ];
    }
}
