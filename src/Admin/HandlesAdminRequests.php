<?php

declare(strict_types=1);

namespace formflow\Admin;

trait HandlesAdminRequests
{
    private function verifyCsrfToken(): bool
    {
        return hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''));
    }

    /** @return array{status: int, body: string, redirect: null} */
    private function htmlResponse(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body, 'redirect' => null];
    }
}
