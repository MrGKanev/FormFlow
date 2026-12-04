<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

final class FormRules
{
    /** @return list<array{name: string, type: string, required: bool, max: int, choices: list<string>}> */
    public static function fields(mixed $input): array
    {
        $result = [];
        foreach (self::lines($input) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) !== 5) {
                throw new InvalidArgumentException('Each field rule needs: name | type | required/optional | maximum length | choices.');
            }
            [$name, $type, $required, $maximum, $choicesText] = $parts;
            $max = filter_var($maximum, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
            $choices = array_values(array_filter(array_map('trim', explode(',', $choicesText)), static fn (string $choice): bool => $choice !== ''));
            if (!self::validName($name) || !in_array($type, ['text', 'email', 'number', 'choice'], true)
                || !in_array($required, ['required', 'optional'], true) || $max === false
                || ($type === 'choice' && $choices === []) || ($type !== 'choice' && $choices !== [])) {
                throw new InvalidArgumentException('Invalid field rule: ' . $name);
            }
            if (isset($result[$name])) {
                throw new InvalidArgumentException('Duplicate field rule: ' . $name);
            }
            $result[$name] = ['name' => $name, 'type' => $type, 'required' => $required === 'required', 'max' => $max, 'choices' => $choices];
        }
        return array_values($result);
    }

    /** @return list<array{field: string, value: string, recipient: string, channels: list<string>}> */
    public static function routes(mixed $input): array
    {
        $result = [];
        foreach (self::lines($input) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) !== 4) {
                throw new InvalidArgumentException('Each routing rule needs: field | value | recipient | channels.');
            }
            [$field, $value, $recipient, $channelsText] = $parts;
            $channels = array_values(array_unique(array_filter(array_map('trim', explode(',', $channelsText)), static fn (string $channel): bool => $channel !== '')));
            if (!self::validName($field) || $value === '' || mb_strlen($value) > 500
                || ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL) === false)
                || array_diff($channels, ['discord', 'slack', 'telegram', 'generic', 'none']) !== []
                || (in_array('none', $channels, true) && count($channels) !== 1)
                || ($recipient === '' && $channels === [])) {
                throw new InvalidArgumentException('Invalid routing rule for field: ' . $field);
            }
            $result[] = ['field' => $field, 'value' => $value, 'recipient' => $recipient, 'channels' => $channels];
        }
        return $result;
    }

    /**
     * @param array<string, string> $fields
     * @param list<array{name: string, type: string, required: bool, max: int, choices: list<string>}> $rules
     */
    public static function validate(array $fields, array $rules): void
    {
        foreach ($rules as $rule) {
            $value = $fields[$rule['name']] ?? '';
            if ($value === '') {
                if ($rule['required']) {
                    throw new InvalidArgumentException(sprintf('Field "%s" is required.', $rule['name']));
                }
                continue;
            }
            if (mb_strlen($value) > $rule['max']) {
                throw new InvalidArgumentException(sprintf('Field "%s" is too long.', $rule['name']));
            }
            $valid = match ($rule['type']) {
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'number' => is_numeric($value) && is_finite((float) $value),
                'choice' => in_array($value, $rule['choices'], true),
                default => true,
            };
            if (!$valid) {
                throw new InvalidArgumentException(sprintf('Field "%s" has an invalid value.', $rule['name']));
            }
        }
    }

    /**
     * @param array<string, string> $fields
     * @param list<array{field: string, value: string, recipient: string, channels: list<string>}> $rules
     * @param list<string> $channels
     * @return array{recipient: string, channels: list<string>}
     */
    public static function destination(array $fields, array $rules, string $recipient, array $channels): array
    {
        foreach ($rules as $rule) {
            if (($fields[$rule['field']] ?? null) === $rule['value']) {
                return ['recipient' => $rule['recipient'] !== '' ? $rule['recipient'] : $recipient, 'channels' => $rule['channels'] === ['none'] ? [] : ($rule['channels'] !== [] ? $rule['channels'] : $channels)];
            }
        }
        return ['recipient' => $recipient, 'channels' => $channels];
    }

    /** @return list<string> */
    private static function lines(mixed $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/\R/u', $input);
            if ($input === false) {
                throw new InvalidArgumentException('Rules must be valid UTF-8.');
            }
        }
        if (!is_array($input) || count($input) > 100) {
            throw new InvalidArgumentException('Rules must contain at most 100 lines.');
        }
        $lines = [];
        foreach ($input as $line) {
            if (!is_string($line) || mb_strlen($line) > 2000) {
                throw new InvalidArgumentException('Invalid rule line.');
            }
            $line = trim($line);
            if ($line !== '') { $lines[] = $line; }
        }
        return $lines;
    }

    private static function validName(string $name): bool
    {
        return preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $name) === 1;
    }
}
