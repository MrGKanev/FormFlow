<?php

declare(strict_types=1);

namespace formflow;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DirectoryTree
{
    /** Removes a directory and everything below it; symlinks are unlinked, never followed. */
    public static function remove(string $directory, bool $keepRoot = false): bool
    {
        $removed = true;
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            $removed = ($entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname())) && $removed;
        }

        return ($keepRoot || rmdir($directory)) && $removed;
    }
}
