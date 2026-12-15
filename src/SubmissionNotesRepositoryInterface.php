<?php

declare(strict_types=1);

namespace formflow;

interface SubmissionNotesRepositoryInterface
{
    /** @param list<string> $tags */
    public function updateInternalNotes(int $submissionId, string $notes, array $tags): void;

    /**
     * Adds or removes one internal tag on every given submission in a single transaction.
     * Notes are untouched, and rows that would not change (tag already present or absent,
     * or already at the tag limit when adding) are skipped.
     *
     * @param list<int> $submissionIds
     * @return list<int> ids whose tags actually changed
     */
    public function changeTag(array $submissionIds, string $tag, bool $add): array;
}
