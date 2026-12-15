<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

/**
 * @phpstan-type UploadConfig array{enabled: bool, max_file_size_mb: int, max_files: int, allowed_extensions: list<string>}
 * @phpstan-type AutoReplyConfig array{enabled: bool, subject: string, body: string}
 * @phpstan-type FormConfig array{
 *     name: string,
 *     recipient: string,
 *     allowed_origins: list<string>,
 *     subject: string,
 *     captcha_provider: string,
 *     require_api_key: bool,
 *     geolocation_enabled: bool,
 *     field_rules: string,
 *     routing_rules: string,
 *     rate_limit_per_ip: array{max: int, window_minutes: int},
 *     daily_limit: int,
 *     delivery_channels: list<string>,
 *     uploads: UploadConfig,
 *     auto_reply: AutoReplyConfig,
 *     export: array<string, mixed>,
 *     success_redirect?: string,
 *     notification_overrides?: array<string, string>,
 *     blocked_patterns?: list<string>,
 *     honeypot_field?: string,
 *     min_fill_seconds?: int,
 *     default_language?: string,
 *     translations?: array<string, array<string, string>>
 * }
 */
final class FormConfigValidator
{
    private const CAPTCHA_PROVIDERS = ['none', 'turnstile', 'hcaptcha', 'recaptcha', 'friendlycaptcha'];
    /** Names the submission handler treats as its own; a honeypot may not shadow them. */
    public const RESERVED_FIELDS = ['_key', '_website', '_ts', 'cf-turnstile-response', 'h-captcha-response', 'g-recaptcha-response', 'frc-captcha-response', 'csrf_token'];
    private const MAX_MIN_FILL_SECONDS = 600;
    private const DELIVERY_CHANNELS = ['discord', 'slack', 'telegram', 'generic'];
    private const WEBHOOK_OVERRIDE_FIELDS = [
        'discord_webhook_url',
        'slack_webhook_url',
        'generic_webhook_url',
        'telegram_bot_token',
        'telegram_chat_id',
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: FormConfig}
     */
    public static function fromAdminInput(array $input, ?string $fixedFormId = null): array
    {
        $formId = $fixedFormId ?? trim((string) ($input['form_id'] ?? ''));
        self::assertFormId($formId);

        $recipient = trim((string) ($input['recipient'] ?? ''));
        self::assertRecipient($recipient);

        $allowedOrigins = self::lines((string) ($input['allowed_origins'] ?? ''));

        if ($allowedOrigins === []) {
            throw new InvalidArgumentException('Add at least one allowed origin.');
        }

        self::assertHttpUrls($allowedOrigins, 'Allowed origins must be valid http or https URLs.');

        $successRedirect = trim((string) ($input['success_redirect'] ?? ''));

        if ($successRedirect !== '' && !self::isHttpUrl($successRedirect)) {
            throw new InvalidArgumentException('Success redirect must be a valid http or https URL.');
        }

        $captchaProvider = isset($input['guided_create']) && !isset($input['captcha_enabled'])
            ? 'none'
            : (string) ($input['captcha_provider'] ?? 'none');

        self::assertCaptchaProvider($captchaProvider);

        $config = [
            'name' => self::formName((string) ($input['form_name'] ?? $formId)),
            'recipient' => $recipient,
            'allowed_origins' => $allowedOrigins,
            'subject' => self::defaultSubject((string) ($input['subject'] ?? '')),
            'captcha_provider' => $captchaProvider,
            'require_api_key' => isset($input['require_api_key']),
            'geolocation_enabled' => isset($input['geolocation_enabled']),
            'field_rules' => self::rulesText($input['field_rules'] ?? '', false),
            'routing_rules' => self::rulesText($input['routing_rules'] ?? '', true),
            'rate_limit_per_ip' => [
                'max' => max(1, (int) ($input['rate_limit_max'] ?? 5)),
                'window_minutes' => max(1, (int) ($input['rate_limit_window'] ?? 10)),
            ],
            'daily_limit' => max(1, (int) ($input['daily_limit'] ?? 200)),
            'delivery_channels' => self::deliveryChannels($input),
            'uploads' => self::uploadsFromAdminInput($input),
        ];

        if ($successRedirect !== '') {
            $config['success_redirect'] = $successRedirect;
        }

        $notificationOverrides = self::notificationOverrides($input);

        if ($notificationOverrides !== []) {
            $config['notification_overrides'] = $notificationOverrides;
        }

        $blockedPatterns = self::lines((string) ($input['blocked_patterns'] ?? ''));

        if ($blockedPatterns !== []) {
            $config['blocked_patterns'] = $blockedPatterns;
        }

        self::applySpamChecks($config, $input);

        $config['auto_reply'] = self::autoReplyFromAdminInput($input);
        $config = self::withTranslations($config, $input['default_language'] ?? '', self::decodeTranslations($input['translations_json'] ?? ''));
        $config['export'] = ExportConfig::normalize(null);

        return [$formId, $config];
    }

    /**
     * @param array<string, mixed> $config
     * @return FormConfig
     */
    public static function normalize(string $formId, array $config, bool $requireAllowedOrigins = false): array
    {
        self::assertFormId($formId);

        $recipient = trim((string) ($config['recipient'] ?? ''));
        self::assertRecipient($recipient);

        $allowedOrigins = self::stringList($config['allowed_origins'] ?? []);

        if ($requireAllowedOrigins && $allowedOrigins === []) {
            throw new InvalidArgumentException('Add at least one allowed origin.');
        }

        self::assertHttpUrls($allowedOrigins, 'Allowed origins must be valid http or https URLs.');

        $successRedirect = trim((string) ($config['success_redirect'] ?? ''));

        if ($successRedirect !== '' && !self::isHttpUrl($successRedirect)) {
            throw new InvalidArgumentException('Success redirect must be a valid http or https URL.');
        }

        $captchaProvider = trim((string) ($config['captcha_provider'] ?? ''));

        if ($captchaProvider === '' && ($config['turnstile'] ?? false) === true) {
            $captchaProvider = 'turnstile';
        }

        if ($captchaProvider === '') {
            $captchaProvider = 'none';
        }

        self::assertCaptchaProvider($captchaProvider);

        $rateLimit = is_array($config['rate_limit_per_ip'] ?? null) ? $config['rate_limit_per_ip'] : [];
        $normalized = [
            'name' => self::formName((string) ($config['name'] ?? $formId)),
            'recipient' => $recipient,
            'allowed_origins' => $allowedOrigins,
            'subject' => self::defaultSubject((string) ($config['subject'] ?? '')),
            'captcha_provider' => $captchaProvider,
            'require_api_key' => !empty($config['require_api_key']),
            'geolocation_enabled' => !empty($config['geolocation_enabled']),
            'field_rules' => self::rulesText($config['field_rules'] ?? '', false),
            'routing_rules' => self::rulesText($config['routing_rules'] ?? '', true),
            'rate_limit_per_ip' => [
                'max' => max(1, (int) ($rateLimit['max'] ?? 5)),
                'window_minutes' => max(1, (int) ($rateLimit['window_minutes'] ?? 10)),
            ],
            'daily_limit' => max(1, (int) ($config['daily_limit'] ?? 200)),
            'delivery_channels' => self::deliveryChannels($config),
            'uploads' => self::uploadsFromConfig($config['uploads'] ?? []),
        ];

        if ($successRedirect !== '') {
            $normalized['success_redirect'] = $successRedirect;
        }

        $blockedPatterns = self::stringList($config['blocked_patterns'] ?? []);

        if ($blockedPatterns !== []) {
            $normalized['blocked_patterns'] = $blockedPatterns;
        }

        self::applySpamChecks($normalized, $config);

        $notificationOverrides = self::notificationOverrides(
            is_array($config['notification_overrides'] ?? null) ? $config['notification_overrides'] : []
        );

        if ($notificationOverrides !== []) {
            $normalized['notification_overrides'] = $notificationOverrides;
        }

        $normalized['auto_reply'] = self::autoReplyFromConfig($config['auto_reply'] ?? []);
        $normalized = self::withTranslations($normalized, $config['default_language'] ?? '', $config['translations'] ?? []);
        $normalized['export'] = ExportConfig::normalize($config['export'] ?? null);

        return $normalized;
    }

    /**
     * Optional extra spam checks, absent unless configured.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $input
     */
    private static function applySpamChecks(array &$target, array $input): void
    {
        $honeypot = trim((string) ($input['honeypot_field'] ?? ''));
        if ($honeypot !== '') {
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $honeypot) !== 1 || in_array($honeypot, self::RESERVED_FIELDS, true)) {
                throw new InvalidArgumentException('Honeypot field must be a simple unused field name (letters, numbers, dash, underscore).');
            }
            $target['honeypot_field'] = $honeypot;
        }
        $minimum = min(self::MAX_MIN_FILL_SECONDS, (int) ($input['min_fill_seconds'] ?? 0));
        if ($minimum > 0) {
            $target['min_fill_seconds'] = $minimum;
        }
    }

    /** @return array<mixed> */
    private static function decodeTranslations(mixed $json): array
    {
        if (!is_string($json) || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Translations must be a JSON object of language codes.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function withTranslations(array $config, mixed $defaultLanguage, mixed $translations): array
    {
        $default = '';
        if (is_string($defaultLanguage) && trim($defaultLanguage) !== '') {
            $default = MessageTemplates::normalizeLanguage($defaultLanguage)
                ?? throw new InvalidArgumentException('Default language must be a language code such as "en" or "pt-br".');
        }
        if (!is_array($translations) || count($translations) > 10) {
            throw new InvalidArgumentException('Use up to 10 translations.');
        }

        $normalized = [];
        foreach ($translations as $language => $texts) {
            $code = MessageTemplates::normalizeLanguage((string) $language)
                ?? throw new InvalidArgumentException('Translation languages must be codes such as "en" or "pt-br".');
            if (!is_array($texts) || isset($normalized[$code])) {
                throw new InvalidArgumentException('Each translation must be an object of texts, once per language.');
            }
            $entry = [];
            foreach (MessageTemplates::FIELDS as $field) {
                $text = $texts[$field] ?? '';
                if (!is_string($text)) {
                    throw new InvalidArgumentException('Translation texts must be strings.');
                }
                $text = trim($text);
                $isSubject = $field !== 'auto_reply_body';
                if (mb_strlen($text) > ($isSubject ? 180 : 10000) || ($isSubject && preg_match('/[\x00-\x1F\x7F]/', $text) === 1)) {
                    throw new InvalidArgumentException('Translation subjects must be one line of up to 180 characters and messages up to 10,000.');
                }
                if ($text !== '') {
                    $entry[$field] = $text;
                }
            }
            if ($entry !== []) {
                $normalized[$code] = $entry;
            }
        }

        if ($default !== '') {
            $config['default_language'] = $default;
        }
        if ($normalized !== []) {
            $config['translations'] = $normalized;
        }

        return $config;
    }

    private static function rulesText(mixed $value, bool $routing): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Rules must be text.');
        }
        $text = trim($value);
        if ($routing) {
            FormRules::routes($text);
        } else {
            FormRules::fields($text);
        }
        return $text;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{enabled: bool, subject: string, body: string}
     */
    private static function autoReplyFromAdminInput(array $input): array
    {
        return self::validateAutoReply(
            isset($input['auto_reply_enabled']),
            (string) ($input['auto_reply_subject'] ?? ''),
            (string) ($input['auto_reply_body'] ?? '')
        );
    }

    /** @return array{enabled: bool, subject: string, body: string} */
    private static function autoReplyFromConfig(mixed $config): array
    {
        $config = is_array($config) ? $config : [];

        return self::validateAutoReply(
            !empty($config['enabled']),
            (string) ($config['subject'] ?? ''),
            (string) ($config['body'] ?? '')
        );
    }

    /** @return array{enabled: bool, subject: string, body: string} */
    private static function validateAutoReply(bool $enabled, string $subject, string $body): array
    {
        $subject = trim($subject);
        $body = trim($body);

        if (mb_strlen($subject) > 180 || mb_strlen($body) > 10000) {
            throw new InvalidArgumentException('Auto-reply subject or message is too long.');
        }

        if ($enabled && ($subject === '' || $body === '')) {
            throw new InvalidArgumentException('Auto-reply subject and message are required when auto-reply is enabled.');
        }

        return ['enabled' => $enabled, 'subject' => $subject, 'body' => $body];
    }

    /**
     * @param array<string, mixed> $input
     * @return UploadConfig
     */
    private static function uploadsFromAdminInput(array $input): array
    {
        $allowedExtensions = array_map(
            static fn (string $extension): string => strtolower(ltrim($extension, '.')),
            self::lines((string) ($input['upload_allowed_extensions'] ?? ''))
        );

        self::assertAllowedExtensions($allowedExtensions);

        return [
            'enabled' => isset($input['guided_create']) || isset($input['uploads_controlled'])
                ? isset($input['uploads_enabled'])
                : true,
            'max_file_size_mb' => min(100, max(1, (int) ($input['upload_max_file_size_mb'] ?? 10))),
            'max_files' => min(20, max(1, (int) ($input['upload_max_files'] ?? 3))),
            'allowed_extensions' => array_values(array_unique($allowedExtensions)),
        ];
    }

    /** @return UploadConfig */
    private static function uploadsFromConfig(mixed $uploads): array
    {
        $uploads = is_array($uploads) ? $uploads : [];
        $allowedExtensions = array_map(
            static fn (string $extension): string => strtolower(ltrim($extension, '.')),
            self::stringList($uploads['allowed_extensions'] ?? [])
        );

        self::assertAllowedExtensions($allowedExtensions);

        return [
            'enabled' => array_key_exists('enabled', $uploads) ? !empty($uploads['enabled']) : true,
            'max_file_size_mb' => min(100, max(1, (int) ($uploads['max_file_size_mb'] ?? 10))),
            'max_files' => min(20, max(1, (int) ($uploads['max_files'] ?? 3))),
            'allowed_extensions' => array_values(array_unique($allowedExtensions)),
        ];
    }

    /** @return list<string> */
    private static function deliveryChannelList(mixed $channels): array
    {
        $channels = is_array($channels) ? $channels : [];

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $channel): string => (string) $channel, $channels),
            static fn (string $channel): bool => in_array($channel, self::DELIVERY_CHANNELS, true)
        )));
    }

    /**
     * @param array<string, mixed> $source
     * @return list<string>
     */
    private static function deliveryChannels(array $source): array
    {
        $channels = array_key_exists('delivery_channels', $source)
            ? $source['delivery_channels']
            : ($source['notification_channels'] ?? []);

        return self::deliveryChannelList($channels);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function notificationOverrides(array $input): array
    {
        $overrides = [];

        foreach (self::WEBHOOK_OVERRIDE_FIELDS as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            self::assertSafeValue($field, $value);

            if ($value !== '') {
                $overrides[$field] = $value;
            }
        }

        foreach (['discord_webhook_url', 'slack_webhook_url', 'generic_webhook_url'] as $field) {
            if (isset($overrides[$field]) && !self::isHttpUrl($overrides[$field])) {
                throw new InvalidArgumentException('Per-form webhook URLs must be valid http or https URLs.');
            }

            if (isset($overrides[$field])) {
                $error = WebhookUrlPolicy::validate($overrides[$field]);
                if ($error !== null) {
                    throw new InvalidArgumentException('Per-form webhook URL is not allowed: ' . $error);
                }
            }
        }

        return $overrides;
    }

    private static function assertFormId(string $formId): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $formId)) {
            throw new InvalidArgumentException('Form ID must be 2-64 lowercase letters, numbers, dashes, or underscores.');
        }
    }

    private static function assertRecipient(string $recipient): void
    {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Recipient must be a valid email address.');
        }
    }

    private static function assertCaptchaProvider(string $provider): void
    {
        if (!in_array($provider, self::CAPTCHA_PROVIDERS, true)) {
            throw new InvalidArgumentException('CAPTCHA provider must be a supported option.');
        }
    }

    /** @param list<string> $urls */
    private static function assertHttpUrls(array $urls, string $message): void
    {
        foreach ($urls as $url) {
            if (!self::isHttpUrl($url)) {
                throw new InvalidArgumentException($message);
            }
        }
    }

    /** @param list<string> $extensions */
    private static function assertAllowedExtensions(array $extensions): void
    {
        foreach ($extensions as $extension) {
            if (!preg_match('/^[a-z0-9]{1,16}$/', $extension)) {
                throw new InvalidArgumentException('Allowed file extensions must contain only letters and numbers.');
            }
        }
    }

    private static function assertSafeValue(string $field, string $value): void
    {
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new InvalidArgumentException("\"{$field}\" cannot contain a line break.");
        }
    }

    private static function defaultSubject(string $subject): string
    {
        $subject = trim($subject);

        return $subject !== '' ? $subject : 'New form submission';
    }

    private static function formName(string $name): string
    {
        $name = trim($name);

        return mb_substr($name !== '' ? $name : 'Untitled form', 0, 120);
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return self::lines($value);
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $entry) {
            $entry = trim((string) $entry);

            if ($entry === '' || in_array($entry, $result, true)) {
                continue;
            }

            $result[] = $entry;
        }

        return $result;
    }

    /** @return list<string> */
    private static function lines(string $value): array
    {
        $lines = preg_split('/\R/', $value) ?: [];
        $result = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || in_array($line, $result, true)) {
                continue;
            }

            $result[] = $line;
        }

        return $result;
    }

    private static function isHttpUrl(string $value): bool
    {
        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);

        return $scheme === 'http' || $scheme === 'https';
    }
}
