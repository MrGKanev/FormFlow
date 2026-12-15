<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SubmissionNotes;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SubmissionNotesTest extends TestCase
{
    public function testNotesAreTrimmedAndTagsDeduplicated(): void
    {
        self::assertSame(
            ['notes' => 'call back', 'tags' => ['urgent', 'lead']],
            SubmissionNotes::parse("  call back \n", ' urgent, lead ,, urgent ')
        );
        self::assertSame(['notes' => '', 'tags' => []], SubmissionNotes::parse('', ' , '));
    }

    public function testBoundaryLimitsAreAccepted(): void
    {
        $tags = implode(',', array_map(static fn (int $i): string => 't' . $i, range(1, SubmissionNotes::MAX_TAGS)));
        $parsed = SubmissionNotes::parse(str_repeat('я', SubmissionNotes::MAX_NOTES_LENGTH), $tags . '');

        self::assertCount(SubmissionNotes::MAX_TAGS, $parsed['tags']);
        self::assertSame(SubmissionNotes::MAX_NOTES_LENGTH, mb_strlen($parsed['notes']));
        self::assertCount(1, SubmissionNotes::parse('', str_repeat('я', SubmissionNotes::MAX_TAG_LENGTH))['tags']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidInput(): iterable
    {
        yield 'notes too long' => [str_repeat('a', SubmissionNotes::MAX_NOTES_LENGTH + 1), ''];
        yield 'too many tags' => ['', implode(',', range(1, SubmissionNotes::MAX_TAGS + 1))];
        yield 'tag too long' => ['', str_repeat('a', SubmissionNotes::MAX_TAG_LENGTH + 1)];
        yield 'control character in tag' => ['', "bad\x07tag"];
        yield 'newline in tag' => ['', "bad\ntag"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInput')]
    public function testInvalidInputIsRejected(string $notes, string $tags): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubmissionNotes::parse($notes, $tags);
    }
}
