<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

/** Five numeric cron fields in UTC; DOM and DOW use standard OR semantics. */
final class ExportCron
{
    public static function next(string $expression, int $after): int
    {
        $parts = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($parts) !== 5) {
            throw new InvalidArgumentException('Use five cron fields: minute hour day month weekday (UTC).');
        }
        $sets = [];
        foreach ([[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]] as $index => [$minimum, $maximum]) {
            $set = [];
            foreach (explode(',', $parts[$index]) as $item) {
                if (!preg_match('/^(\*|\d+(?:-\d+)?)(?:\/(\d+))?$/D', $item, $matches)) {
                    throw new InvalidArgumentException('Cron supports numeric lists, ranges, wildcards and steps.');
                }
                $step = isset($matches[2]) ? (int) $matches[2] : 1;
                $range = explode('-', $matches[1]);
                $from = $matches[1] === '*' ? $minimum : (int) $range[0];
                $to = $matches[1] === '*' || (count($range) === 1 && isset($matches[2])) ? $maximum : (int) ($range[1] ?? $range[0]);
                if ($from < $minimum || $to > $maximum || $from > $to || $step < 1 || $step > $maximum - $minimum + 1) {
                    throw new InvalidArgumentException('Cron value or step is out of range.');
                }
                for ($value = $from; $value <= $to; $value += $step) {
                    $set[$index === 4 && $value === 7 ? 0 : $value] = true;
                }
            }
            ksort($set);
            $sets[] = $set;
        }
        $startDay = intdiv($after, 86400) * 86400;
        // Scan days, then allowed hours/minutes; invalid dates never cause a minute-by-minute loop.
        for ($offset = 0; $offset <= 366 * 8; $offset++) {
            $day = $startDay + $offset * 86400;
            if (!isset($sets[3][(int) gmdate('n', $day)])) {
                continue;
            }
            $dom = isset($sets[2][(int) gmdate('j', $day)]);
            $dow = isset($sets[4][(int) gmdate('w', $day)]);
            $matchesDay = str_starts_with($parts[2], '*') || str_starts_with($parts[4], '*') ? $dom && $dow : $dom || $dow;
            if (!$matchesDay) {
                continue;
            }
            foreach (array_keys($sets[1]) as $hour) {
                foreach (array_keys($sets[0]) as $minute) {
                    $candidate = $day + $hour * 3600 + $minute * 60;
                    if ($candidate > $after) {
                        return $candidate;
                    }
                }
            }
        }
        throw new InvalidArgumentException('Cron expression has no occurrence in the next eight years.');
    }
}
