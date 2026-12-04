<?php

declare(strict_types=1);

namespace formflow\Admin;

use InvalidArgumentException;
use MaxMind\Db\Reader;
use Throwable;

final class GeoIpDatabaseManager
{
    private const MAX_BYTES = 134217728;

    public function __construct(private readonly string $root)
    {
    }

    /** @param array<string, mixed> $upload */
    public function importUploaded(array $upload): void
    {
        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('The database exceeds the server upload limit. Check PHP upload_max_filesize and post_max_size.');
        }
        $source = $upload['tmp_name'] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)) {
            throw new InvalidArgumentException('Choose a successfully uploaded MaxMind .mmdb file.');
        }

        $this->validate($source);
        $directory = $this->root . '/storage/geoip';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Unable to create the geolocation database directory.');
        }
        $temporary = tempnam($directory, '.geoip-');
        if ($temporary === false) {
            throw new InvalidArgumentException('Unable to prepare the geolocation database.');
        }

        try {
            if (!move_uploaded_file($source, $temporary) || !chmod($temporary, 0640)
                || !rename($temporary, $directory . '/GeoLite2.mmdb')) {
                throw new InvalidArgumentException('Unable to install the geolocation database.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Validate before replacing an existing working database. */
    public function validate(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('The database must be a non-empty .mmdb file of at most 128 MiB.');
        }
        try {
            $reader = new Reader($path);
            try {
                $type = $reader->metadata()->databaseType;
            } finally {
                $reader->close();
            }
        } catch (Throwable) {
            throw new InvalidArgumentException('The file is not a valid MaxMind database.');
        }
        if (!in_array($type, ['GeoLite2-City', 'GeoLite2-Country', 'GeoIP2-City', 'GeoIP2-Country'], true)) {
            throw new InvalidArgumentException('Import a MaxMind City or Country database.');
        }
    }
}
