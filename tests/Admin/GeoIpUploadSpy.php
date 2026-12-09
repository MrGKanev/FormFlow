<?php

declare(strict_types=1);

namespace formflow\Admin;

final class GeoIpUploadSpy
{
    public static ?string $source = null;
    public static ?string $fail = null;
}

function is_uploaded_file(string $path): bool
{
    return $path === GeoIpUploadSpy::$source || \is_uploaded_file($path);
}

function move_uploaded_file(string $from, string $to): bool
{
    if ($from !== GeoIpUploadSpy::$source) {
        return \move_uploaded_file($from, $to);
    }
    return GeoIpUploadSpy::$fail !== 'move' && \rename($from, $to);
}

function chmod(string $path, int $mode): bool
{
    return GeoIpUploadSpy::$fail === 'chmod' && str_starts_with(basename($path), '.geoip-') ? false : \chmod($path, $mode);
}

function rename(string $from, string $to): bool
{
    return GeoIpUploadSpy::$fail === 'rename' && basename($to) === 'GeoLite2.mmdb' ? false : \rename($from, $to);
}
