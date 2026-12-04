<?php

declare(strict_types=1);

namespace formflow;

use MaxMind\Db\Reader;
use Throwable;

/** Resolves an address locally and retains only an approximate location. */
final class GeoLocation
{
    public function __construct(private readonly string $databasePath)
    {
    }

    /** @return array{country: ?string, city: ?string}|null */
    public function lookup(?string $ip): ?array
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false || !is_readable($this->databasePath)) {
            return null;
        }

        try {
            $reader = new Reader($this->databasePath);
            try {
                $record = $reader->get($ip);
            } finally {
                $reader->close();
            }
            if (!is_array($record)) {
                return null;
            }
            $country = $record['country']['names']['en'] ?? null;
            $city = $record['city']['names']['en'] ?? null;
            return [
                'country' => is_string($country) ? $country : null,
                'city' => is_string($city) ? $city : null,
            ];
        } catch (Throwable $exception) {
            error_log('GeoIP lookup failed: ' . $exception->getMessage());
            return null;
        }
    }
}
