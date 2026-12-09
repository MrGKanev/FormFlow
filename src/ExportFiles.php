<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

/** Private export files and Git checkouts never share the application working tree. */
final class ExportFiles
{
    public static function directory(string $path): void
    {
        $parent = dirname($path);
        if ($parent !== $path) {
            self::directory($parent);
        }
        if (is_link($path)) {
            throw new RuntimeException('Symlinks are not allowed in export paths.');
        }
        if (!is_dir($path)) {
            if (!@mkdir($path, 0700) && !is_dir($path)) {
                throw new RuntimeException('Cannot create export directory.');
            }
        }
    }

    public static function path(string $root, string $relative): string
    {
        ExportConfig::assertRelativePath($relative);
        self::directory($root);
        $parts = explode('/', $relative);
        $file = array_pop($parts);
        foreach ($parts as $part) {
            $root .= '/' . $part;
            self::directory($root);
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
