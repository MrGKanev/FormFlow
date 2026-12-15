<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\FormApiKeyRepositoryInterface;
use formflow\FormConfigRepositoryInterface;
use formflow\FormConfigValidator;
use InvalidArgumentException;
use Throwable;

final class AdminFormService
{
    /** @param array<string, array<string, mixed>> $forms */
    public function __construct(
        private readonly array $forms,
        private readonly FormConfigRepositoryInterface $formRepository,
        private readonly FormApiKeyRepositoryInterface $apiKeys
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(array $input): string
    {
        if (trim((string) ($input['form_id'] ?? '')) === '') {
            $input['form_id'] = $this->generateFormId($input);
        }

        [$formId, $config] = FormConfigValidator::fromAdminInput($input);

        if (isset($this->forms[$formId]) || $this->formRepository->exists($formId)) {
            throw new InvalidArgumentException('A form with this ID already exists.');
        }

        $this->formRepository->create($formId, $config);
        try {
            $this->apiKeys->regenerate($formId);
        } catch (Throwable $exception) {
            $this->formRepository->delete($formId);
            throw $exception;
        }

        return $formId;
    }

    /** @param array<string, mixed> $input */
    private function generateFormId(array $input): string
    {
        $name = trim((string) ($input['form_name'] ?? $input['template'] ?? 'form'));
        $ascii = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) : false;
        $base = strtolower((string) ($ascii === false ? $name : $ascii));
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        $base = substr($base !== '' ? $base : 'form', 0, 50);

        do {
            $formId = $base . '-' . bin2hex(random_bytes(3));
        } while (isset($this->forms[$formId]) || $this->formRepository->exists($formId));

        return $formId;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(string $formId, array $input): void
    {
        [, $config] = FormConfigValidator::fromAdminInput($input, $formId);
        $config['export'] = \formflow\ExportConfig::normalize($this->forms[$formId]['export'] ?? null);
        $this->formRepository->update($formId, $config);
    }

    public function delete(string $formId): void
    {
        $this->formRepository->delete($formId);
    }

    /** @return list<string> */
    public function dynamicFormIds(): array
    {
        return array_keys($this->formRepository->all());
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function valuesFromConfig(string $formId, array $config): array
    {
        $config = FormConfigValidator::normalize($formId, $config);

        return [
            'form_id' => $formId,
            'form_name' => $config['name'],
            'recipient' => $config['recipient'],
            'geolocation_enabled' => $config['geolocation_enabled'],
            'field_rules' => $config['field_rules'],
            'routing_rules' => $config['routing_rules'],
            'allowed_origins' => implode(PHP_EOL, $config['allowed_origins']),
            'subject' => $config['subject'],
            'success_redirect' => (string) ($config['success_redirect'] ?? ''),
            'rate_limit_max' => (string) $config['rate_limit_per_ip']['max'],
            'rate_limit_window' => (string) $config['rate_limit_per_ip']['window_minutes'],
            'daily_limit' => (string) $config['daily_limit'],
            'captcha_provider' => $config['captcha_provider'],
            'require_api_key' => !empty($config['require_api_key']) ? '1' : '',
            'blocked_patterns' => implode(PHP_EOL, $config['blocked_patterns'] ?? []),
            'honeypot_field' => $config['honeypot_field'] ?? '',
            'min_fill_seconds' => (string) ($config['min_fill_seconds'] ?? 0),
            'upload_max_file_size_mb' => (string) $config['uploads']['max_file_size_mb'],
            'upload_max_files' => (string) $config['uploads']['max_files'],
            'upload_allowed_extensions' => implode(PHP_EOL, $config['uploads']['allowed_extensions']),
            'uploads_enabled' => !empty($config['uploads']['enabled']) ? '1' : '',
            'delivery_channels' => $config['delivery_channels'],
            'discord_webhook_url' => (string) ($config['notification_overrides']['discord_webhook_url'] ?? ''),
            'slack_webhook_url' => (string) ($config['notification_overrides']['slack_webhook_url'] ?? ''),
            'generic_webhook_url' => (string) ($config['notification_overrides']['generic_webhook_url'] ?? ''),
            'telegram_bot_token' => (string) ($config['notification_overrides']['telegram_bot_token'] ?? ''),
            'telegram_chat_id' => (string) ($config['notification_overrides']['telegram_chat_id'] ?? ''),
            'auto_reply_enabled' => !empty($config['auto_reply']['enabled']) ? '1' : '',
            'auto_reply_subject' => $config['auto_reply']['subject'],
            'auto_reply_body' => $config['auto_reply']['body'],
            'default_language' => (string) ($config['default_language'] ?? ''),
            'translations_json' => isset($config['translations'])
                ? json_encode($config['translations'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : '',
        ];
    }
}
