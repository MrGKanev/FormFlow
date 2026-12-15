<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AuditLogRepositoryInterface;
use formflow\FormConfigRepositoryInterface;
use InvalidArgumentException;
use Throwable;

final class AdminConfigController
{
    private readonly AdminConfigTransferService $transfer;

    /** @param array<string, array<string, mixed>> $forms */
    public function __construct(
        private readonly AdminSettingsService $settingsService,
        private readonly FormConfigRepositoryInterface $formRepository,
        private readonly array $forms,
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminAuth $auth
    ) {
        $this->transfer = new AdminConfigTransferService($settingsService);
    }

    /**
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    public function export(): array
    {
        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(403, '<h1>Forbidden</h1>');
        }

        $data = $this->transfer->exportData(
            $this->settingsService->currentSettings(),
            $this->forms,
            $this->settingsService->securityConfig()
        );
        $this->recordAudit('config.export', 'Exported configuration.');

        return [
            'status' => 200,
            'body' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'redirect' => null,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="formflow-config.json"',
            ],
        ];
    }

    /**
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    public function import(): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return $this->htmlResponse(405, '<h1>Method not allowed</h1>');
        }

        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(419, '<h1>Invalid CSRF token.</h1>');
        }

        $json = trim((string) ($_POST['config_json'] ?? ''));
        $data = json_decode($json, true);

        if (!is_array($data)) {
            return $this->htmlResponse(422, '<h1>Invalid config JSON.</h1>');
        }

        try {
            $prepared = $this->transfer->prepareImport($data, $this->settingsService->currentSettings(), $this->settingsService->securityConfig());
        } catch (InvalidArgumentException $exception) {
            return $this->htmlResponse(422, '<h1>' . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . '</h1>');
        }

        $rollback = [
            'settings' => $this->settingsService->currentSettings(),
            'security' => $this->settingsService->securityConfig(),
            'forms' => $this->formRepository->all(),
        ];

        try {
            if ($prepared['settings'] !== null) {
                $this->settingsService->writeSettings($prepared['settings']);
                $this->recordAudit('settings.update', 'Updated global settings.');
            }

            if ($prepared['security'] !== null) {
                $this->settingsService->writeSecurityConfig(
                    $prepared['security']['blocked_ips'],
                    $prepared['security']['trusted_proxies'],
                    $prepared['security']['trusted_ip_headers']
                );
            }

            foreach ($prepared['forms'] as $formId => $config) {
                $this->formRepository->update($formId, $config);
            }
        } catch (Throwable $exception) {
            $this->restoreImportedConfig($rollback);

            return $this->htmlResponse(
                422,
                '<h1>' . htmlspecialchars('Config import failed and was rolled back: ' . $exception->getMessage(), ENT_QUOTES, 'UTF-8') . '</h1>'
            );
        }

        $this->recordAudit('config.import', 'Imported configuration.');

        return ['status' => 302, 'body' => '', 'redirect' => '/admin/settings?saved=1'];
    }

    /**
     * @param array{
     *     settings: array<string, mixed>,
     *     security: array<string, mixed>,
     *     forms: array<string, array<string, mixed>>
     * } $snapshot
     */
    private function restoreImportedConfig(array $snapshot): void
    {
        try {
            $settings = $this->settingsService->settingsFromInput($snapshot['settings']);
            $this->settingsService->writeSettings($settings);
            $security = $this->settingsService->securityFromConfig($snapshot['security']);
            $this->settingsService->writeSecurityConfig(
                $security['blocked_ips'],
                $security['trusted_proxies'],
                $security['trusted_ip_headers']
            );

            $currentForms = $this->formRepository->all();

            foreach (array_keys($currentForms) as $formId) {
                if (!array_key_exists($formId, $snapshot['forms'])) {
                    $this->formRepository->delete((string) $formId);
                }
            }

            foreach ($snapshot['forms'] as $formId => $config) {
                $this->formRepository->update($formId, $config);
            }
        } catch (Throwable $rollbackException) {
            error_log('Config import rollback failed: ' . $rollbackException->getMessage());
        }
    }

    private function recordAudit(string $action, string $detail): void
    {
        $this->auditLog?->record($this->auth->username(), $action, $detail);
    }

    private function verifyCsrfToken(): bool
    {
        return hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''));
    }

    /** @return array{status: int, body: mixed, redirect: null} */
    private function htmlResponse(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body, 'redirect' => null];
    }
}
