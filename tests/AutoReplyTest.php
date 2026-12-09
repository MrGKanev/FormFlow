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

    public function testDisabledAutoReplyDoesNotCallAnySenderMethod(): void
    {
        $sender = $this->createMockForIntersectionOfInterfaces([\formflow\MailSenderInterface::class, \formflow\AutoReplySenderInterface::class]);
        $sender->expects($this->never())->method('send');
        $sender->expects($this->never())->method('sendAutoReply');
        AutoReply::send($sender, 'contact', ['auto_reply' => ['enabled' => false]], ['email' => 'ada@example.com']);
    }

    public static function invalidEmails(): iterable
    {
        yield 'missing' => [null];
        yield 'array' => [['address' => 'ada@example.com']];
        yield 'object' => [(object) ['address' => 'ada@example.com']];
        yield 'boolean' => [true];
        yield 'malformed' => ['not-an-email'];
        yield 'header injection' => ["ada@example.com\r\nBcc: victim@example.com"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidEmails')]
    public function testInvalidRecipientCannotGenerateAutoReply(mixed $email): void
    {
        self::assertNull(AutoReply::message('contact', ['auto_reply' => ['enabled' => true]], ['email' => $email]));
    }

    public function testUploadTemplateDisplaysPublicDetailsWithoutPrivateStoragePaths(): void
    {
        $message = AutoReply::message('contact', ['auto_reply' => [
            'enabled' => true, 'subject' => 'Received {{file}}', 'body' => '{{file}}',
        ]], ['email' => ' ada@example.com ', 'file' => [
            'type' => 'upload', 'original_name' => 'document.pdf', 'size_bytes' => 1536, 'mime_type' => 'application/pdf',
            'stored_name' => 'private-filename.pdf', 'relative_path' => '/private/upload/path',
        ]]);
        self::assertSame('ada@example.com', $message['recipient']);
        self::assertSame('Received document.pdf (1.5 KB, application/pdf)', $message['subject']);
        self::assertSame('document.pdf (1.5 KB, application/pdf)', $message['body']);
        self::assertStringNotContainsString('private', json_encode($message, JSON_THROW_ON_ERROR));
    }
}
