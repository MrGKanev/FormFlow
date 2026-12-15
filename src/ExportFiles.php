<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

/** Private export files and Git checkouts never share the application working tree. */
final class ExportFiles
{
    /**
     * Creates $path privately. Everything above $root (a deployment `current` link, `/var` on macOS)
     * is trusted; $root itself and every component below it must not be a symlink.
     */
    public static function directory(string $path, string $root): void
    {
        $root = strlen($root) > 1 ? rtrim($root, '/') : $root;
        if ($path !== $root && !str_starts_with($path, $root === '/' ? '/' : $root . '/')) {
            throw new RuntimeException('Export path is outside its root.');
        }
        if (in_array('..', explode('/', $path), true) || in_array('..', explode('/', $root), true)) {
            throw new RuntimeException('Export path must not contain parent references.');
        }
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create export directory.');
        }
        $current = $root;
        foreach (explode('/', substr($path, strlen($root))) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            $current = rtrim($current, '/') . '/' . $part;
            if (is_link($current)) {
                throw new RuntimeException('Symlinks are not allowed in export paths.');
            }
            if (!is_dir($current) && !@mkdir($current, 0700) && !is_dir($current)) {
                throw new RuntimeException('Cannot create export directory.');
            }
        }
    }

    /** @param string|null $boundary Trust boundary for symlink checks; defaults to $root. */
    public static function path(string $root, string $relative, ?string $boundary = null): string
    {
        ExportConfig::assertRelativePath($relative);
        $boundary ??= $root;
        self::directory($root, $boundary);
        $parts = explode('/', $relative);
        $file = array_pop($parts);
        foreach ($parts as $part) {
            $root .= '/' . $part;
            self::directory($root, $boundary);
        }
        $path = $root . '/' . $file;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Invalid export file path.');
        }
        return $path;
    }

    public static function copy(string $source, string $destination): void
    {
        $temporary = tempnam(dirname($destination), '.export-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create export temporary file.');
        }
        try {
            if (!copy($source, $temporary) || !rename($temporary, $destination)) {
                throw new RuntimeException('Cannot atomically copy export file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function write(string $path, string $content): void
    {
        $temporary = tempnam(dirname($path), '.export-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create export temporary file.');
        }
        try {
            if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $path)) {
                throw new RuntimeException('Cannot atomically write export file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
