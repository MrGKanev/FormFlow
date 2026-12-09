<?php

declare(strict_types=1);

namespace formflow\Install;

final class InstallWriteSpy
{
    public static ?string $failDestination = null;
}

function rename(string $from, string $to): bool
{
    return $to === InstallWriteSpy::$failDestination ? false : \rename($from, $to);
}
