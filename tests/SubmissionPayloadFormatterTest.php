<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\SubmissionPayloadFormatter;
use PHPUnit\Framework\TestCase;

final class SubmissionPayloadFormatterTest extends TestCase
{
    public function testScalarsAreTrimmedAndKeysStringified(): void
    {
        self::assertSame(['name' => 'Ada', '0' => '42', 'flag' => '1'], SubmissionPayloadFormatter::displayFields(['name' => '  Ada ', 0 => 42, 'flag' => true]));
    }

    public function testUploadShowsNameSizeAndMimeType(): void
    {
        $upload = ['type' => 'upload', 'original_name' => 'cv.pdf', 'size_bytes' => 2048, 'mime_type' => 'application/pdf'];

        self::assertSame('cv.pdf (2.0 KB, application/pdf)', SubmissionPayloadFormatter::displayValue($upload));
        self::assertSame('cv.pdf (10 B, application/pdf)', SubmissionPayloadFormatter::displayValue([...$upload, 'size_bytes' => 10]));
        self::assertSame('cv.pdf (3.0 MB, application/pdf)', SubmissionPayloadFormatter::displayValue([...$upload, 'size_bytes' => 3 * 1024 * 1024]));
        self::assertSame('cv.pdf (5.0 GB, application/pdf)', SubmissionPayloadFormatter::displayValue([...$upload, 'size_bytes' => 5 * 1024 ** 3]));
    }

    public function testUploadWithMissingDetailsDegradesGracefully(): void
    {
        self::assertSame('upload', SubmissionPayloadFormatter::displayValue(['type' => 'upload']));
        self::assertSame('a.txt', SubmissionPayloadFormatter::displayValue(['type' => 'upload', 'original_name' => 'a.txt']));
        self::assertSame('a.txt (text/plain)', SubmissionPayloadFormatter::displayValue(['type' => 'upload', 'original_name' => 'a.txt', 'mime_type' => 'text/plain']));
        self::assertSame('a.txt (0 B)', SubmissionPayloadFormatter::displayValue(['type' => 'upload', 'original_name' => 'a.txt', 'size_bytes' => -5]));
    }

    public function testNestedArraysAreEncodedAsUnescapedJson(): void
    {
        self::assertSame('{"city":"София","url":"a/b"}', SubmissionPayloadFormatter::displayValue(['city' => 'София', 'url' => 'a/b']));
    }
}
