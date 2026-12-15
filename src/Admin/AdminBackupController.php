<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AuditLogRepositoryInterface;
use Throwable;

final class AdminBackupController
{
    public function __construct(
        private readonly AdminSettingsService $settingsService,
        private readonly string $root,
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminAuth $auth
    ) {
    }

    /**
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    public function download(): array
    {
        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(403, '<h1>Forbidden</h1>');
        }

        $settings = $this->settingsService->currentSettings();
        $path = (string) ($settings['database_path'] ?? 'storage/submissions.sqlite');
        $backup = new AdminBackupService($this->root);
        $path = $backup->databasePath($path);

        if ($path === null) {
            return $this->htmlResponse(403, '<h1>Backup path is not allowed.</h1>');
        }

        if (!is_file($path)) {
            return $this->htmlResponse(404, '<h1>Database not found.</h1>');
        }

        if (!$backup->isSqliteDatabase($path)) {
            return $this->htmlResponse(422, '<h1>Backup file is not a SQLite database.</h1>');
        }

        try {
            $this->recordAudit('backup.download', 'Downloaded SQLite backup.');
            $content = $backup->snapshotDatabase($path);
        } catch (Throwable $exception) {
            error_log($exception->__toString());
            return $this->htmlResponse(503, '<h1>Backup is temporarily unavailable.</h1>');
        }

        return [
            'status' => 200,
            'body' => $content,
            'redirect' => null,
            'headers' => [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="formflow-submissions.sqlite"',
                'Cache-Control' => 'no-store',
            ],
        ];
    }

    private function verifyCsrfToken(): bool
    {
        return hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''));
    }

    private function recordAudit(string $action, string $detail): void
    {
        $this->auditLog?->record($this->auth->username(), $action, $detail);
    }

    /** @return array{status: int, body: mixed, redirect: null} */
    private function htmlResponse(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body, 'redirect' => null];
    }
}
