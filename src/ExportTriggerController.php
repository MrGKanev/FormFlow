<?php

declare(strict_types=1);

namespace formflow;

use Closure;
use Throwable;

final class ExportTriggerController
{
    /** @param Closure(): array<string, array<string, mixed>> $forms
     * @param Closure(): SubmissionApprovalRepositoryInterface $submissions */
    public function __construct(private readonly Closure $forms, private readonly Closure $submissions)
    {
    }

    public function handle(string $formId, string $method, string $authorization): HttpResponse
    {
        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'];
        if ($method !== 'POST') {
            return new HttpResponse(405, ['error' => 'Method not allowed'], headers: $headers + ['Allow' => 'POST']);
        }
        try {
            $forms = ($this->forms)();
            $config = ExportConfig::normalize($forms[$formId]['export'] ?? null);
            $token = $config['webhook_token_env'] === '' ? '' : (getenv($config['webhook_token_env']) ?: '');
            if (!$config['enabled'] || !in_array('webhook', $config['triggers'], true) || $token === '' || !hash_equals('Bearer ' . $token, $authorization)) {
                return new HttpResponse(401, ['error' => 'Unauthorized'], headers: $headers);
            }
            // Coalesce into a per-form revision, rather than running Git in the HTTP request.
            ($this->submissions)()->queueExport($formId);
            return new HttpResponse(202, ['queued' => true], headers: $headers);
        } catch (Throwable) {
            return new HttpResponse(503, ['error' => 'Export queue is unavailable.'], headers: $headers);
        }
    }
}
