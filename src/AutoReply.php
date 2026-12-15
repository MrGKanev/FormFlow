<?php

declare(strict_types=1);

namespace formflow;

final class AutoReply
{
    /**
     * @param array<string, mixed> $fields
     * @return array{recipient: string, subject: string, body: string}|null
     * @param array<string, mixed> $config
     */
    public static function message(string $formId, array $config, array $fields): ?array
    {
        $settings = is_array($config['auto_reply'] ?? null) ? $config['auto_reply'] : [];
        $recipient = $fields['email'] ?? null;

        if (empty($settings['enabled']) || !is_string($recipient) || filter_var(trim($recipient), FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $values = MessageTemplates::values($formId, $fields);
        $subject = MessageTemplates::template($config, $fields, 'auto_reply_subject', (string) ($settings['subject'] ?? 'We received your message'));
        $body = MessageTemplates::template($config, $fields, 'auto_reply_body', (string) ($settings['body'] ?? 'Thank you. We received your message and will reply soon.'));

        return [
            'recipient' => trim($recipient),
            'subject' => MessageTemplates::render($subject, $values, true),
            'body' => MessageTemplates::render($body, $values),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fields
     */
    public static function send(MailSenderInterface $sender, string $formId, array $config, array $fields): void
    {
        if (!$sender instanceof AutoReplySenderInterface) {
            return;
        }

        $message = self::message($formId, $config, $fields);

        if ($message !== null) {
            $sender->sendAutoReply($message['recipient'], $message['subject'], $message['body']);
        }
    }
}
