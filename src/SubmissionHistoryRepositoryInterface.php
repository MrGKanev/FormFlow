<?php

declare(strict_types=1);

namespace formflow;

/** Who changed a submission's status, approval, notes or tags, and when. */
interface SubmissionHistoryRepositoryInterface
{
    /** Never stores note text; $detail is a short summary such as "pending -> approved". */
    public function recordHistory(int $submissionId, string $actor, string $event, string $detail): void;

    /** @return list<array{actor: string, event: string, detail: string, created_at: string}> oldest first */
    public function history(int $submissionId): array;
}
