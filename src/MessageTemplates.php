<?php

declare(strict_types=1);

namespace formflow;

/**
 * Per-form, per-language message templates for the notification subject and the auto-reply.
 *
 * Templates are plain text with `{{field}}` placeholders. Rendering is a single regular
 * expression pass over the template: nothing is evaluated or included, submitted values are
 * never re-scanned for placeholders, and unknown placeholders render as empty text. Output is
 * plain text; the mailer escapes it when it builds the HTML part.
 */
final class MessageTemplates
{
    public const LANGUAGE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,2}$/D';
    public const FIELDS = ['subject', 'auto_reply_subject', 'auto_reply_body'];
    private const LANGUAGE_FIELDS = ['language', 'lang', 'locale'];

    /**
     * @param array<string, string> $values
     * @param bool $singleLine replace control characters in substituted values, for mail headers
     */
    public static function render(string $template, array $values, bool $singleLine = false): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_-]+)\s*\}\}/',
            static function (array $matches) use ($values, $singleLine): string {
                $value = $values[$matches[1]] ?? '';

                return $singleLine ? self::singleLine($value) : $value;
            },
            $template
        );
    }

    public static function singleLine(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    /** Lower-cases and normalizes "de_AT" to "de-at"; null when it is not a plausible language tag. */
    public static function normalizeLanguage(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $language = strtolower(str_replace('_', '-', trim($value)));

        return preg_match(self::LANGUAGE_PATTERN, $language) === 1 ? $language : null;
    }

    /**
     * The configured language to use for a submission: the language the visitor asked for
     * (a `language`, `lang` or `locale` field), else its primary subtag, else the form's
     * default language. Null when no translation applies.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fields
     */
    public static function language(array $config, array $fields): ?string
    {
        $translations = is_array($config['translations'] ?? null) ? $config['translations'] : [];

        foreach (self::LANGUAGE_FIELDS as $name) {
            $requested = self::normalizeLanguage($fields[$name] ?? null);
            if ($requested === null) {
                continue;
            }
            foreach ([$requested, explode('-', $requested)[0]] as $candidate) {
                if (isset($translations[$candidate])) {
                    return $candidate;
                }
            }
        }

        return self::normalizeLanguage($config['default_language'] ?? null);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fields
     */
    public static function notificationSubject(string $formId, array $config, array $fields): string
    {
        $subject = self::template($config, $fields, 'subject', (string) ($config['subject'] ?? ''));
        if (trim($subject) === '') {
            $subject = 'New form submission';
        }

        return self::render($subject, self::values($formId, $fields), true);
    }

    /**
     * Picks the template text: the visitor's language, then the form's default language,
     * then the untranslated base text. Each field falls back independently.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fields
     */
    public static function template(array $config, array $fields, string $key, string $base): string
    {
        $translations = is_array($config['translations'] ?? null) ? $config['translations'] : [];
        $candidates = [self::language($config, $fields), self::normalizeLanguage($config['default_language'] ?? null)];

        foreach ($candidates as $language) {
            $text = $language !== null && is_array($translations[$language] ?? null) ? ($translations[$language][$key] ?? null) : null;
            if (is_string($text) && trim($text) !== '') {
                return $text;
            }
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, string>
     */
    public static function values(string $formId, array $fields): array
    {
        $values = [];
        foreach (SubmissionPayloadFormatter::displayFields($fields) as $key => $value) {
            $values[(string) $key] = (string) $value;
        }
        // Set last so a submitted "form_id" field cannot override the system value.
        $values['form_id'] = $formId;

        return $values;
    }
}
