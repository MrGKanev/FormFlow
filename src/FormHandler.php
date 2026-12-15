<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @phpstan-type StoredUpload array{type: 'upload', original_name: string, stored_name: string, size_bytes: int, mime_type: string} */
final class FormHandler
{
    private const MAX_TEXT_FIELDS = 100;

    /**
     * @param array<string, array<string, mixed>> $forms
     */
    public function __construct(
        private readonly array $forms,
        private readonly MailSenderInterface $mailService,
        private readonly SubmissionRepositoryInterface $repository,
        private readonly TurnstileVerifierInterface $turnstile,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly string $ipHashSecret,
        private readonly FormApiKeyRepositoryInterface $apiKeys,
        private readonly ?WebhookNotifierInterface $webhookNotifier = null,
        private readonly string $uploadDirectory = '',
        private readonly ?CaptchaVerifierInterface $captchaVerifier = null,
        private readonly ?string $clientIp = null,
        private readonly bool $deferMail = false,
        private readonly ?GeoLocation $geoLocation = null
    ) {
    }

    public function handle(string $formId): HttpResponse
    {
        if (!isset($this->forms[$formId])) {
            return HttpResponse::json(404, ['success' => false, 'message' => 'Form not found.']);
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return HttpResponse::json(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        $rawConfig = $this->forms[$formId];
        $config = FormConfigValidator::normalize($formId, $rawConfig);

        $this->assertAllowedOrigin($config);

        $ipHash = $this->ipHash($this->clientIp());

        // The API key gate runs before any rate-limit accounting: unauthenticated
        // requests are rejected on a cheap comparison and must not be able to burn
        // through the per-IP or (shared, form-wide) daily submission budget.
        $this->assertApiKey($formId, !empty($config['require_api_key']));

        $honeypotField = (string) ($config['honeypot_field'] ?? '');
        $minimumFill = (int) ($config['min_fill_seconds'] ?? 0);
        $honeypotTriggered = !empty($_POST['_website']) || ($honeypotField !== '' && !empty($_POST[$honeypotField]));
        // The page stamps `_ts` (unix seconds) when it renders the form. It is
        // client-supplied, so this only deters bots that submit instantly. A
        // missing or malformed stamp is treated as a bot; a plausible but too
        // recent one (or a client clock ahead of ours) gets a visible error so a
        // human is not silently dropped.
        $tooFast = false;
        $invalidStamp = false;
        if ($minimumFill > 0 && !$honeypotTriggered) {
            $stamp = (string) ($_POST['_ts'] ?? '');
            $invalidStamp = preg_match('/^[0-9]{1,12}$/D', $stamp) !== 1;
            $tooFast = !$invalidStamp && Clock::nowTimestamp() - (int) $stamp < $minimumFill;
        }

        if ($tooFast) {
            return HttpResponse::json(422, ['success' => false, 'message' => 'Please wait a moment before submitting the form.']);
        }

        if ($honeypotTriggered || $invalidStamp) {
            if ($this->rateLimiter->reserveBlockedLog($formId)) {
                try {
                    $honeypotFields = $this->extractFields($_POST);
                } catch (InvalidArgumentException) {
                    $honeypotFields = [];
                }

                $location = !empty($config['geolocation_enabled']) ? $this->geoLocation?->lookup($this->clientIp()) : null;
                $this->repository->create($formId, $honeypotFields, $ipHash, $honeypotTriggered ? 'blocked_honeypot' : 'blocked_spam', $location['country'] ?? null, $location['city'] ?? null);
            }

            return HttpResponse::json(
                200,
                ['success' => true, 'message' => 'Submission accepted.'],
                $config['success_redirect'] ?? null
            );
        }

        $textFields = $this->extractFields($_POST, $honeypotField);
        $fields = array_merge(
            $textFields,
            $this->extractUploadedFiles($_FILES, $config['uploads'])
        );

        try {
            $this->validateEmailField($fields);

            $spamFilter = new SpamFilter($config['blocked_patterns'] ?? []);

            if ($spamFilter->isSpam(SubmissionPayloadFormatter::displayFields($fields))) {
                $this->deleteStoredUploads($fields);
                if ($this->rateLimiter->reserveBlockedLog($formId)) {
                    $location = !empty($config['geolocation_enabled']) ? $this->geoLocation?->lookup($this->clientIp()) : null;
                    $this->repository->create($formId, $textFields, $ipHash, 'blocked_spam', $location['country'] ?? null, $location['city'] ?? null);
                }

                return HttpResponse::json(
                    200,
                    ['success' => true, 'message' => 'Submission accepted.'],
                    $config['success_redirect'] ?? null
                );
            }

            $captchaProvider = $this->captchaProvider($config);

            if ($captchaProvider !== 'none') {
                $token = (string) ($_POST[$this->captchaResponseField($captchaProvider)] ?? '');
                $verified = $captchaProvider === 'turnstile'
                    ? $this->turnstile->verify($token, $this->clientIp())
                    : ($this->captchaVerifier?->verify($captchaProvider, $token, $this->clientIp()) ?? false);

                if (!$verified) {
                    $this->deleteStoredUploads($fields);

                    return HttpResponse::json(422, ['success' => false, 'message' => 'CAPTCHA validation failed.']);
                }
            }

            // Only submissions that pass the inexpensive authentication and the
            // CAPTCHA gate consume the form's shared delivery budget.
            $rateLimitResponse = $this->rateLimitResponse($formId, $ipHash, $config);

            if ($rateLimitResponse !== null) {
                $this->deleteStoredUploads($fields);

                return $rateLimitResponse;
            }

            // Field rules run only for requests that already passed the origin,
            // API key, honeypot, spam, CAPTCHA and rate-limit gates, so bots get
            // no validation feedback. An uploaded file satisfies a rule by name.
            $ruleFields = $textFields;
            foreach (array_diff_key($fields, $textFields) as $name => $upload) {
                $ruleFields[(string) $name] = $upload['original_name'];
            }
            FormRules::validate($ruleFields, FormRules::fields($config['field_rules']));
            $destination = FormRules::destination($textFields, FormRules::routes($config['routing_rules']), $config['recipient'], $config['delivery_channels']);

            $location = !empty($config['geolocation_enabled']) ? $this->geoLocation?->lookup($this->clientIp()) : null;
            $submissionId = $this->repository->create(
                $formId,
                $fields,
                $ipHash,
                $this->deferMail ? 'pending_mail' : 'received',
                $location['country'] ?? null,
                $location['city'] ?? null,
                $destination['recipient']
            );
        } catch (Throwable $exception) {
            $this->deleteStoredUploads($fields);

            throw $exception;
        }

        if (!$this->deferMail) {
            try {
                $this->mailService->send(
                    $destination['recipient'],
                    MessageTemplates::notificationSubject($formId, $config, $fields),
                    SubmissionPayloadFormatter::displayFields($fields)
                );

            } catch (Throwable $exception) {
                $this->repository->markFailed($submissionId, $exception->getMessage());

                throw new RuntimeException('Unable to send the submission email.', 0, $exception);
            }
            // A bookkeeping failure after SMTP accepted the mail must not be
            // treated as a send failure, or the retry worker sends it twice.
            $this->repository->markSent($submissionId);

            try {
                AutoReply::send($this->mailService, $formId, $config, $fields);
            } catch (Throwable $exception) {
                error_log(sprintf('Auto-reply failed for form "%s": %s', $formId, $exception->getMessage()));
            }
        }

        try {
            $overrides = is_array($config['notification_overrides'] ?? null)
                ? $config['notification_overrides']
                : [];
            $this->webhookNotifier?->notify($formId, $fields, $destination['channels'], $overrides);
        } catch (Throwable $exception) {
            error_log(sprintf('Webhook notification failed for form "%s": %s', $formId, $exception->getMessage()));
        }

        return HttpResponse::json(
            200,
            [
                'success' => true,
                'message' => $this->deferMail ? 'Submission accepted.' : 'Submission sent successfully.',
            ],
            $config['success_redirect'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertAllowedOrigin(array $config): void
    {
        $allowedOrigins = $config['allowed_origins'] ?? [];

        if ($allowedOrigins === []) {
            return;
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

        if (is_string($origin)) {
            if (in_array($origin, $allowedOrigins, true)) {
                return;
            }

            throw new InvalidArgumentException('Origin is not allowed.');
        }

        $referer = $_SERVER['HTTP_REFERER'] ?? null;

        if (is_string($referer)) {
            foreach ($allowedOrigins as $allowedOrigin) {
                if ($referer === $allowedOrigin) {
                    return;
                }

                if (str_starts_with($referer, rtrim($allowedOrigin, '/') . '/')) {
                    return;
                }
            }
        }

        throw new InvalidArgumentException('Origin is not allowed.');
    }

    private function assertApiKey(string $formId, bool $required): void
    {
        $expectedKey = $this->apiKeys->get($formId);

        if ($expectedKey === null) {
            if ($required) {
                throw new InvalidArgumentException('API key is required.');
            }

            return;
        }

        $providedKey = (string) ($_POST['_key'] ?? '');

        if (!hash_equals($expectedKey, $providedKey)) {
            throw new InvalidArgumentException('Invalid API key.');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function captchaProvider(array $config): string
    {
        $provider = (string) ($config['captcha_provider'] ?? '');

        return in_array($provider, ['turnstile', 'hcaptcha', 'recaptcha', 'friendlycaptcha'], true)
            ? $provider
            : 'none';
    }

    private function captchaResponseField(string $provider): string
    {
        return match ($provider) {
            'turnstile' => 'cf-turnstile-response',
            'hcaptcha' => 'h-captcha-response',
            'recaptcha' => 'g-recaptcha-response',
            'friendlycaptcha' => 'frc-captcha-response',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private function extractFields(array $input, string $honeypotField = ''): array
    {
        $result = [];

        foreach ($input as $field => $value) {
            $field = (string) $field;

            if ($this->isSystemField($field) || ($honeypotField !== '' && $field === $honeypotField)) {
                continue;
            }

            if (count($result) >= self::MAX_TEXT_FIELDS) {
                throw new InvalidArgumentException('Too many form fields.');
            }

            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }

            $value = trim((string) $value);

            if (mb_strlen($value) > 10000) {
                throw new InvalidArgumentException(sprintf('Field "%s" is too long.', $field));
            }

            $result[$field] = $value;
        }

        return $result;
    }

    /** @param array<string, mixed> $config */
    private function rateLimitResponse(string $formId, ?string $ipHash, array $config): ?HttpResponse
    {
        $perIpLimit = array_merge(['max' => 5, 'window_minutes' => 10], $config['rate_limit_per_ip'] ?? []);

        $exceeded = $this->rateLimiter->consume($formId, $ipHash, (int) $perIpLimit['window_minutes'], (int) $perIpLimit['max'], (int) ($config['daily_limit'] ?? 200));

        if ($exceeded === 'ip') {
            return HttpResponse::json(429, ['success' => false, 'message' => 'Too many submissions. Please try again later.']);
        }

        if ($exceeded === 'daily') {
            return HttpResponse::json(429, ['success' => false, 'message' => 'Daily submission limit reached for this form.']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed> $policy
     * @return array<string, StoredUpload>
     */
    private function extractUploadedFiles(array $files, array $policy): array
    {
        if ($files === [] || $this->uploadDirectory === '') {
            return [];
        }

        if (array_key_exists('enabled', $policy) && empty($policy['enabled'])) {
            throw new InvalidArgumentException('File uploads are not enabled for this form.');
        }

        if (
            !is_dir($this->uploadDirectory)
            && !mkdir($this->uploadDirectory, 0775, true)
            && !is_dir($this->uploadDirectory)
        ) {
            throw new InvalidArgumentException('Upload directory could not be created.');
        }

        $stored = [];
        $policy = array_merge([
            'max_file_size_mb' => 10,
            'max_files' => 3,
            'allowed_extensions' => [],
        ], $policy);

        $entries = $this->uploadedFileEntries($files);
        $acceptedEntries = [];

        foreach ($entries as $field => $file) {
            if ($file['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $acceptedEntries[$field] = $file;
        }

        if (count($acceptedEntries) > (int) $policy['max_files']) {
            throw new InvalidArgumentException('Too many files were uploaded.');
        }

        foreach ($acceptedEntries as $field => $file) {
            $this->validateUploadedFile($field, $file, $policy);
        }

        try {
            foreach ($acceptedEntries as $field => $file) {
                $this->storeUploadedFile($field, $file, $stored);
            }
        } catch (Throwable $exception) {
            $this->deleteStoredUploads($stored);

            throw $exception;
        }

        return $stored;
    }

    /**
     * @param array<string, mixed> $files
     * @return array<string, array{name: string, tmp_name: string, error: int, size: int}>
     */
    private function uploadedFileEntries(array $files): array
    {
        $entries = [];

        foreach ($files as $field => $file) {
            if (!is_array($file) || !isset($file['error'])) {
                continue;
            }

            if (is_array($file['error'])) {
                foreach ($file['error'] as $index => $error) {
                    $entries[(string) $field . '_' . (int) $index] = [
                        'name' => (string) ($file['name'][$index] ?? ''),
                        'tmp_name' => (string) ($file['tmp_name'][$index] ?? ''),
                        'error' => (int) $error,
                        'size' => (int) ($file['size'][$index] ?? 0),
                    ];
                }

                continue;
            }

            $entries[(string) $field] = [
                'name' => (string) ($file['name'] ?? ''),
                'tmp_name' => (string) ($file['tmp_name'] ?? ''),
                'error' => (int) $file['error'],
                'size' => (int) ($file['size'] ?? 0),
            ];
        }

        return $entries;
    }

    /**
     * @param array{name: string, tmp_name: string, error: int, size: int} $file
     * @param array<string, mixed> $policy
     */
    private function validateUploadedFile(string $field, array $file, array $policy): void
    {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(sprintf('Upload "%s" failed.', $field));
        }

        if ($file['size'] > (int) $policy['max_file_size_mb'] * 1024 * 1024) {
            throw new InvalidArgumentException(sprintf('Upload "%s" is too large.', $field));
        }

        $extension = strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExtensions = $policy['allowed_extensions'];
        $dangerousExtensions = [
            'bat',
            'cmd',
            'com',
            'exe',
            'js',
            'msi',
            'phtml',
            'php',
            'phar',
            'ps1',
            'sh',
            'vbs',
        ];

        if (in_array($extension, $dangerousExtensions, true)) {
            throw new InvalidArgumentException(sprintf('Upload "%s" has an unsupported file type.', $field));
        }

        if (is_array($allowedExtensions) && $allowedExtensions !== [] && !in_array($extension, $allowedExtensions, true)) {
            throw new InvalidArgumentException(sprintf('Upload "%s" has an unsupported file type.', $field));
        }

        $this->validateUploadedMimeType($field, $file, $extension);
    }

    /** @param array{name: string, tmp_name: string, error: int, size: int} $file */
    private function validateUploadedMimeType(string $field, array $file, string $extension): void
    {
        if (!is_file($file['tmp_name']) || !function_exists('finfo_open')) {
            return;
        }

        $expected = [
            'csv' => ['text/csv', 'text/plain'],
            'gif' => ['image/gif'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'json' => ['application/json', 'text/plain'],
            'pdf' => ['application/pdf'],
            'png' => ['image/png'],
            'txt' => ['text/plain'],
            'webp' => ['image/webp'],
        ][$extension] ?? null;

        if ($expected === null) {
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return;
        }

        $mimeType = finfo_file($finfo, $file['tmp_name']);

        if (!is_string($mimeType) || !in_array($mimeType, $expected, true)) {
            throw new InvalidArgumentException(sprintf('Upload "%s" has an unsupported MIME type.', $field));
        }
    }

    /**
     * @param array{name: string, tmp_name: string, error: int, size: int} $file
     * @param array<string, StoredUpload> $stored
     */
    private function storeUploadedFile(string $field, array $file, array &$stored): void
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($file['name'])) ?: 'upload.bin';
        $storedName = Clock::compactTimestamp() . '-' . bin2hex(random_bytes(6)) . '-' . $safeName;
        $target = rtrim($this->uploadDirectory, '/') . '/' . $storedName;
        $moved = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], $target)
            : rename($file['tmp_name'], $target);

        if (!$moved) {
            throw new InvalidArgumentException(sprintf('Upload "%s" could not be stored.', $field));
        }

        $stored[$field] = [
            'type' => 'upload',
            'original_name' => $file['name'],
            'stored_name' => $storedName,
            'size_bytes' => $file['size'],
            'mime_type' => $this->detectMimeType($target),
        ];
    }

    private function detectMimeType(string $path): string
    {
        if (!is_file($path) || !function_exists('finfo_open')) {
            return 'application/octet-stream';
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return 'application/octet-stream';
        }

        $mimeType = finfo_file($finfo, $path);

        return is_string($mimeType) && $mimeType !== '' ? $mimeType : 'application/octet-stream';
    }

    /** @param array<string, mixed> $fields */
    private function deleteStoredUploads(array $fields): void
    {
        UploadFileCleaner::deletePayloadUploads($fields, $this->uploadDirectory);
    }

    private function isSystemField(string $field): bool
    {
        return in_array($field, [
            '_key',
            '_website',
            '_ts',
            'cf-turnstile-response',
            'h-captcha-response',
            'g-recaptcha-response',
            'frc-captcha-response',
            'csrf_token',
        ], true);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function validateEmailField(array $fields): void
    {
        if (!isset($fields['email']) || $fields['email'] === '') {
            return;
        }

        if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('The email field is invalid.');
        }
    }

    private function clientIp(): ?string
    {
        if ($this->clientIp !== null && $this->clientIp !== '') {
            return $this->clientIp;
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    private function ipHash(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }

        return hash_hmac('sha256', $ip . '|' . Clock::currentMonth(), $this->ipHashSecret);
    }
}
