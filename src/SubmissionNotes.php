<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

/** Parses and validates administrator-only notes and comma separated tags. */
final class SubmissionNotes
{
    public const MAX_NOTES_LENGTH = 5000;
    public const MAX_TAGS = 10;
    public const MAX_TAG_LENGTH = 40;

    /** @throws InvalidArgumentException when the value is not a single valid tag */
    public static function parseTag(string $tag): string
    {
        $tag = trim($tag);

        if ($tag === '' || str_contains($tag, ',') || mb_strlen($tag) > self::MAX_TAG_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $tag) === 1) {
            throw new InvalidArgumentException('Invalid tag.');
        }

        return $tag;
    }

    /**
     * @return array{notes: string, tags: list<string>}
     * @throws InvalidArgumentException when the notes or tags exceed the limits
     */
    public static function parse(string $notes, string $tagInput): array
    {
        $notes = trim($notes);
        $tags = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $tagInput)),
            static fn (string $tag): bool => $tag !== ''
        )));

        if (mb_strlen($notes) > self::MAX_NOTES_LENGTH || count($tags) > self::MAX_TAGS) {
            throw new InvalidArgumentException('Notes or tags exceed the allowed size.');
        }

        foreach ($tags as $tag) {
            if (mb_strlen($tag) > self::MAX_TAG_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $tag) === 1) {
                throw new InvalidArgumentException('Invalid tag.');
            }
        }

        return ['notes' => $notes, 'tags' => $tags];
    }
}
