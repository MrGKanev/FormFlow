<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AuditLogRepositoryInterface;

final class AdminAuditController
{
    public function __construct(
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminViewRenderer $renderer
    ) {
    }

    /**
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    public function handle(): array
    {
        $perPage = 50;
        $page = max(1, (int) ($_GET['page'] ?? 1));

        return ['status' => 200, 'redirect' => null, 'body' => $this->renderer->render('audit', [
            'entries' => $this->auditLog?->list($perPage, ($page - 1) * $perPage) ?? [],
            'page' => $page,
            'perPage' => $perPage,
            'total' => $this->auditLog?->count() ?? 0,
        ], 'Audit log')];
    }
}
