<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

final class AtomicFile
{
    /** Follows config symlinks so the real target is replaced, not the link. */
    public static function resolve(string $path): string
    {
        for ($depth = 0; is_link($path); $depth++) {
            if ($depth >= 16) {
                throw new InvalidArgumentException('Config symlink chain is too long.');
            }

            $target = readlink($path);

            if ($target === false) {
                throw new InvalidArgumentException('Unable to resolve the config symlink.');
            }

            $path = str_starts_with($target, DIRECTORY_SEPARATOR)
                ? $target
                : dirname($path) . DIRECTORY_SEPARATOR . $target;
        }

        return $path;
    }

    /** Writes through a temporary file and rename; throws InvalidArgumentException (config callers). */
    public static function write(string $path, string $content): void
    {
        $error = self::attempt(self::resolve($path), $content);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
    }

    /**
     * Atomic write without throwing: returns an error message, or null on success.
     * The path is used as given, so symlinks are not followed.
     */
    public static function attempt(string $path, string $content, string $prefix = ''): ?string
    {
        $temporaryPath = tempnam(dirname($path), $prefix !== '' ? $prefix : basename($path) . '.tmp.');

        if ($temporaryPath === false) {
            return 'Unable to create a temporary file.';
        }

        try {
            if (file_put_contents($temporaryPath, $content) !== strlen($content)) {
                return 'Unable to write the file.';
            }

            return rename($temporaryPath, $path) ? null : 'Unable to replace the file.';
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
