<?php

declare(strict_types=1);

namespace formflow;

final class StringLists
{
    /** @return list<string> */
    public static function lines(string $value): array
    {
        return self::unique(preg_split('/\R/', $value) ?: []);
    }

    /** @return list<string> */
    public static function from(mixed $value): array
    {
        if (is_string($value)) {
            return self::lines($value);
        }

        return is_array($value) ? self::unique($value) : [];
    }

    /**
     * @param array<mixed> $entries
     * @return list<string>
     */
    private static function unique(array $entries): array
    {
        $result = [];

        foreach ($entries as $entry) {
            $entry = trim((string) $entry);

            if ($entry !== '' && !in_array($entry, $result, true)) {
                $result[] = $entry;
            }
        }

        return $result;
    }
}
