<?php

declare(strict_types=1);

namespace formflow;

interface SubmissionApprovalRepositoryInterface
{
    public function setApproval(int $submissionId, string $approval): void;

    /** @return iterable<array<string, mixed>> */
    public function iterateApproved(string $formId): iterable;
}
