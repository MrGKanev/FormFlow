<?php

declare(strict_types=1);

namespace formflow;

final class ByteSize
{
    public static function human(int $bytes): string
    {
        $bytes = max(0, $bytes);
        $value = (float) $bytes;
        $unit = 'B';

        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($value < 1024 || $unit === 'GB') {
                break;
            }

            $value /= 1024;
        }

        return $unit === 'B' ? $bytes . ' B' : number_format($value, 1) . ' ' . $unit;
    }
}
