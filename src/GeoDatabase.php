<?php

declare(strict_types=1);

namespace formflow;

use MaxMind\Db\Reader;
use Throwable;

final class GeoDatabase
{
    /** @return array{path: string, type: string, built_at: int}|null */
    public static function latest(string $root): ?array
    {
        $best = null;
        foreach (['GeoLite2.mmdb', 'GeoLite2-City.mmdb', 'GeoLite2-Country.mmdb'] as $name) {
            $path = $root . '/storage/geoip/' . $name;
            if (!is_readable($path)) {
                continue;
            }
            try {
                $reader = new Reader($path);
                try {
                    $metadata = $reader->metadata();
                    $type = $metadata->databaseType;
                    $built = (int) $metadata->buildEpoch;
                } finally {
                    $reader->close();
                }
                if (!in_array($type, ['GeoLite2-City', 'GeoLite2-Country', 'GeoIP2-City', 'GeoIP2-Country'], true) || $built <= 0) {
                    continue;
                }
                if ($best === null || $built > $best['built_at']) {
                    $best = ['path' => $path, 'type' => $type, 'built_at' => $built];
                }
            } catch (Throwable) {
                // Keep using another valid database if an update is incomplete.
            }
        }
        return $best;
    }
}
