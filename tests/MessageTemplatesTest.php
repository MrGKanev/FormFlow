<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\AutoReply;
use formflow\FormConfigValidator;
use formflow\MailDeliveryWorker;
use formflow\MessageTemplates;
use formflow\SqliteSubmissionRepository;
use formflow\Tests\Fakes\FakeMailSender;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MessageTemplatesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function config(): array
    {
        return [
            'subject' => 'New message from {{name}}',
            'default_language' => 'en',
            'auto_reply' => ['enabled' => true, 'subject' => 'Thanks {{name}}', 'body' => 'Hello {{name}}'],
            'translations' => [
                'en' => ['auto_reply_subject' => 'Thanks (en) {{name}}', 'auto_reply_body' => 'Hello (en) {{name}}'],
                'de' => ['subject' => 'Neue Nachricht von {{name}}', 'auto_reply_subject' => 'Danke {{name}}', 'auto_reply_body' => 'Hallo {{name}}'],
                'pt-br' => ['auto_reply_body' => 'Ola {{name}}'],
            ],
        ];
    }

    public function testRendersOnlySimplePlaceholdersAndNeverEvaluatesValues(): void
    {
        $values = ['name' => '{{secret}} <b>x</b>', 'secret' => 'S3CRET', 'a-b_1' => 'ok'];

        self::assertSame(
            '{{secret}} <b>x</b> | ok |  | {{ not valid }} | <?php echo 1; ?> | ${name} | {name}',
            MessageTemplates::render('{{name}} | {{ a-b_1 }} | {{missing}} | {{ not valid }} | <?php echo 1; ?> | ${name} | {name}', $values)
        );
    }

    public function testSingleLineRenderingStripsControlCharactersFromSubstitutedValues(): void
    {
        self::assertSame(
            'Hi Ada Bcc: x@example.com',
            MessageTemplates::render('Hi {{name}}', ['name' => "Ada\r\nBcc: x@example.com"], true)
        );
    }

    public function testLanguageSelectionUsesRequestedThenPrimarySubtagThenDefault(): void
    {
        $config = $this->config();

        self::assertSame('de', MessageTemplates::language($config, ['lang' => 'DE']));
        self::assertSame('de', MessageTemplates::language($config, ['language' => 'de_AT']));
        self::assertSame('pt-br', MessageTemplates::language($config, ['locale' => 'pt_BR']));
        self::assertSame('en', MessageTemplates::language($config, ['lang' => 'fr']));
        self::assertSame('en', MessageTemplates::language($config, []));
        self::assertSame('en', MessageTemplates::language($config, ['lang' => ['de']]));
        self::assertSame('en', MessageTemplates::language($config, ['lang' => "de\n<script>"]));
        self::assertNull(MessageTemplates::language(['translations' => []], ['lang' => 'de']));
    }

    public function testAutoReplyUsesTranslationWithPerFieldFallback(): void
    {
        $de = AutoReply::message('contact', $this->config(), ['email' => 'a@example.com', 'name' => 'Ada', 'lang' => 'de']);
        self::assertSame('Danke Ada', $de['subject']);
        self::assertSame('Hallo Ada', $de['body']);

        // pt-br only translates the body: the subject falls back to default language (en), not the base.
        $pt = AutoReply::message('contact', $this->config(), ['email' => 'a@example.com', 'name' => 'Ada', 'lang' => 'pt-br']);
        self::assertSame('Thanks (en) Ada', $pt['subject']);
        self::assertSame('Ola Ada', $pt['body']);

        $unknown = AutoReply::message('contact', $this->config(), ['email' => 'a@example.com', 'name' => 'Ada', 'lang' => 'xx']);
        self::assertSame('Hello (en) Ada', $unknown['body']);

        $config = $this->config();
        unset($config['default_language'], $config['translations']['en']);
        $base = AutoReply::message('contact', $config, ['email' => 'a@example.com', 'name' => 'Ada', 'lang' => 'xx']);
        self::assertSame('Thanks Ada', $base['subject']);
        self::assertSame('Hello Ada', $base['body']);
    }

    public function testAutoReplySubjectCannotInjectHeaders(): void
    {
        $message = AutoReply::message('contact', $this->config(), ['email' => 'a@example.com', 'name' => "Ada\r\nBcc: v@example.com"]);

        self::assertStringNotContainsString("\n", $message['subject']);
        self::assertStringNotContainsString("\r", $message['subject']);
    }

    public function testNotificationSubjectIsTranslatedRenderedAndFallsBack(): void
    {
        $config = $this->config();

        self::assertSame('Neue Nachricht von Ada', MessageTemplates::notificationSubject('contact', $config, ['name' => 'Ada', 'lang' => 'de']));
        self::assertSame('New message from Ada', MessageTemplates::notificationSubject('contact', $config, ['name' => 'Ada', 'lang' => 'fr']));
        self::assertSame('Plain', MessageTemplates::notificationSubject('contact', ['subject' => 'Plain'], ['name' => 'Ada']));
        self::assertSame('New form submission', MessageTemplates::notificationSubject('contact', [], []));
    }

    public function testMailWorkerSendsTranslatedNotificationSubject(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['name' => 'Ada', 'lang' => 'de'], null, 'pending_mail');
        $mail = new FakeMailSender();

        (new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com'] + $this->config()], $mail, $repository))->process();

        self::assertSame('Neue Nachricht von Ada', $mail->sentMessages[0]['subject']);
    }

    public function testValidatorNormalizesAndValidatesTranslations(): void
    {
        $base = ['recipient' => 'hello@example.com', 'allowed_origins' => ['https://example.com']];
        $config = FormConfigValidator::normalize('contact', $base + [
            'default_language' => 'EN',
            'translations' => [
                'EN' => ['subject' => ' Hello ', 'auto_reply_body' => 'Hi', 'ignored' => 'x'],
                'de' => ['auto_reply_subject' => 'Danke'],
            ],
        ]);

        self::assertSame('en', $config['default_language']);
        self::assertSame([
            'en' => ['subject' => 'Hello', 'auto_reply_body' => 'Hi'],
            'de' => ['auto_reply_subject' => 'Danke'],
        ], $config['translations']);
        self::assertArrayNotHasKey('translations', FormConfigValidator::normalize('contact', $base));
        self::assertArrayNotHasKey('default_language', FormConfigValidator::normalize('contact', $base));

        foreach ([
            ['translations' => ['not a language' => ['subject' => 'x']]],
            ['translations' => ['de' => ['subject' => "a\nb"]]],
            ['translations' => ['de' => ['subject' => str_repeat('x', 181)]]],
            ['translations' => ['de' => ['auto_reply_body' => str_repeat('x', 10001)]]],
            ['translations' => ['de' => 'text']],
            ['default_language' => 'bad lang!'],
            ['translations' => array_fill_keys(['aa', 'bb', 'cc', 'dd', 'ee', 'ff', 'gg', 'hh', 'ii', 'jj', 'kk'], ['subject' => 'x'])],
        ] as $invalid) {
            try {
                FormConfigValidator::normalize('contact', $base + $invalid);
                self::fail('Expected rejection of ' . json_encode($invalid));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testAdminInputAcceptsTranslationsJson(): void
    {
        [, $config] = FormConfigValidator::fromAdminInput([
            'form_id' => 'contact', 'recipient' => 'hello@example.com', 'allowed_origins' => 'https://example.com',
            'default_language' => 'en',
            'translations_json' => '{"de":{"subject":"Hallo {{name}}"}}',
        ]);
        self::assertSame(['de' => ['subject' => 'Hallo {{name}}']], $config['translations']);

        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::fromAdminInput([
            'form_id' => 'contact', 'recipient' => 'hello@example.com', 'allowed_origins' => 'https://example.com',
            'translations_json' => '{not json',
        ]);
    }
}
