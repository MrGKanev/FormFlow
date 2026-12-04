<?php

declare(strict_types=1);

namespace formflow;

interface SubmissionNotesRepositoryInterface
{
    /** @param list<string> $tags */
    public function updateInternalNotes(int $submissionId, string $notes, array $tags): void;
}
