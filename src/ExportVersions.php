<?php

declare(strict_types=1);

namespace formflow;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class ExportVersions
{
    public function __construct(private readonly string $root)
    {
    }

    /** @param array<string, string> $files
     * @return string */
    public function save(string $formId, array $files, int $limit): string
    {
        $checksums = [];
        foreach ($files as $filename => $path) {
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new RuntimeException('Cannot checksum export version.');
            }
            $checksums[$filename] = $hash;
        }
        ksort($checksums);
        $id = hash('sha256', json_encode($checksums, JSON_THROW_ON_ERROR));
        $directory = $this->directory($formId);
        $manifestPath = ExportFiles::path($directory . '/' . $id, 'manifest.json', $this->root);
        if ($this->manifest($manifestPath, $id) === null) {
            foreach ($files as $filename => $path) {
                ExportFiles::copy($path, ExportFiles::path($directory . '/' . $id . '/files', $filename, $this->root));
            }
            // Publish the manifest last: interrupted versions are never listed as complete.
            ExportFiles::write($manifestPath, json_encode(['id' => $id, 'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'), 'files' => $checksums], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $versions = $this->all($formId);
        $retained = 1;
        foreach ($versions as $version) {
            if ($version['id'] === $id) {
                continue;
            }
            if ($retained++ < max(1, $limit)) {
                continue;
            }
            $this->remove($directory . '/' . $version['id']);
        }
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $formId): array
    {
        $directory = $this->directory($formId);
        $versions = [];
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (!$entry->isDir() || $entry->isLink() || !preg_match('/^[a-f0-9]{64}$/D', $entry->getFilename())) {
                continue;
            }
            $manifest = $this->manifest($entry->getPathname() . '/manifest.json', $entry->getFilename());
            if ($manifest !== null) {
                $versions[] = $manifest;
            }
        }
        usort($versions, static fn (array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);
        return $versions;
    }

    /** @return array<string, mixed>|null */
    private function manifest(string $path, string $id): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $content = @file_get_contents($path);
        $manifest = $content === false ? null : json_decode($content, true);
        return is_array($manifest) && ($manifest['id'] ?? null) === $id
            && is_string($manifest['created_at'] ?? null) && is_array($manifest['files'] ?? null)
            ? $manifest : null;
    }

    private function directory(string $formId): string
    {
        $directory = $this->root . '/storage/export-versions/' . hash('sha256', $formId);
        ExportFiles::directory($directory, $this->root);
        return $directory;
    }

    private function remove(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $removed = $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            if (!$removed) {
                throw new RuntimeException('Cannot prune export version.');
            }
        }
        if (!rmdir($directory)) {
            throw new RuntimeException('Cannot prune export version directory.');
        }
    }
}
