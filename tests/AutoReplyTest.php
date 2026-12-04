<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\AutoReply;
use PHPUnit\Framework\TestCase;

final class AutoReplyTest extends TestCase
{
    public function testSystemFormIdCannotBeOverriddenBySubmittedField(): void
    {
        $message = AutoReply::message('contact', [
            'auto_reply' => ['enabled' => true, 'subject' => 'Form {{form_id}}', 'body' => 'Hello {{name}}'],
        ], ['email' => 'ada@example.com', 'form_id' => 'other', 'name' => 'Ada']);

        self::assertSame('Form contact', $message['subject']);
        self::assertSame('Hello Ada', $message['body']);
    }
}
