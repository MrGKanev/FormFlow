<?php

declare(strict_types=1);

namespace formflow\Admin;

/** Expects the using class to hold `$auditLog` (?AuditLogRepositoryInterface) and `$auth` (AdminAuth). */
trait RecordsAudit
{
    private function recordAudit(string $action, string $detail): void
    {
        $this->auditLog?->record($this->auth->username(), $action, $detail);
    }
}
