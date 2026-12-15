<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AdminUserRepositoryInterface;
use formflow\AuditLogRepositoryInterface;
use InvalidArgumentException;

final class AdminUserController
{
    public function __construct(
        private readonly ?AdminUserRepositoryInterface $adminUsers,
        private readonly AdminSettingsService $settingsService,
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminAuth $auth,
        private readonly AdminViewRenderer $renderer
    ) {
    }

    /**
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    public function handle(): array
    {
        if ($this->adminUsers === null) {
            return $this->htmlResponse(503, '<h1>Admin users are not available.</h1>');
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$this->verifyCsrfToken()) {
                return $this->htmlResponse(419, '<h1>Invalid CSRF token.</h1>');
            }

            $action = (string) ($_POST['action'] ?? 'create');

            try {
                if ($action === 'create') {
                    $username = trim((string) ($_POST['username'] ?? ''));
                    $password = (string) ($_POST['password'] ?? '');
                    $totpSecret = trim((string) ($_POST['totp_secret'] ?? ''));

                    if (!preg_match('/^[A-Za-z0-9_.@-]{3,80}$/', $username)) {
                        throw new InvalidArgumentException('Username must be 3-80 characters: letters, numbers, dot, dash, underscore, or @.');
                    }

                    if (strlen($password) < 8) {
                        throw new InvalidArgumentException('Password must be at least 8 characters.');
                    }

                    $this->adminUsers->create($username, password_hash($password, PASSWORD_DEFAULT), $totpSecret !== '' ? $totpSecret : null);
                    $this->recordAudit('admin_user.create', 'Created admin user "' . $username . '".');
                }

                if ($action === 'delete') {
                    $id = (int) ($_POST['id'] ?? 0);
                    $this->adminUsers->delete($id);
                    $this->recordAudit('admin_user.delete', 'Deleted admin user #' . $id . '.');
                }
            } catch (InvalidArgumentException $exception) {
                return $this->htmlResponse(422, $this->renderUsers($exception->getMessage()));
            }

            return ['status' => 302, 'body' => '', 'redirect' => '/admin/users'];
        }

        return $this->htmlResponse(200, $this->renderUsers(null));
    }

    private function renderUsers(?string $error): string
    {
        return $this->renderer->render('users', [
            'error' => $error,
            'users' => $this->adminUsers?->list() ?? [],
            'csrfToken' => $_SESSION['csrf_token'],
            'bootstrapUsername' => $this->settingsService->currentSettings()['admin_username'] ?? 'admin',
        ], 'Admin users');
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
