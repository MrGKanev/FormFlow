<?php

declare(strict_types=1);

namespace formflow;

interface SubmissionApprovalRepositoryInterface
{
    public function setApproval(int $submissionId, string $approval): void;

    /** @return iterable<array<string, mixed>> */
    public function iterateApproved(string $formId): iterable;

    /** @param array<string, mixed> $config
     * @return iterable<array<string, mixed>> */
    public function iteratePublic(string $formId, array $config): iterable;

    /** @return array<string, int> */
    public function exportChanges(string $formId): array;

    public function queueExport(string $formId): void;
}
