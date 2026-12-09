<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportVersions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExportVersionsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-export-versions-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->root = (string) realpath($directory);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function directory(string $id): string
    {
        return $this->root . '/storage/export-versions/' . hash('sha256', 'contact') . '/' . $id;
    }

    public function testSavedVersionKeepsOriginalBytesAfterSourcesChange(): void
    {
        file_put_contents($this->root . '/source.json', '{"name":"Original"}');
        $versions = new ExportVersions($this->root);
        $id = $versions->save('contact', ['entries.json' => $this->root . '/source.json'], 2);
        $manifest = $versions->all('contact')[0];
        file_put_contents($this->root . '/source.json', '{"name":"Changed"}');
        $saved = $this->directory($id) . '/files/entries.json';
        self::assertSame('{"name":"Original"}', file_get_contents($saved));
        self::assertSame(hash_file('sha256', $saved), $manifest['files']['entries.json']);
        self::assertNotSame(hash_file('sha256', $this->root . '/source.json'), $manifest['files']['entries.json']);
        self::assertSame($manifest, $versions->all('contact')[0]);
    }

    public function testInterruptedVersionStaysHiddenUntilAllFilesAreCopiedOnRetry(): void
    {
        file_put_contents($this->root . '/first.json', '{"name":"First"}');
        file_put_contents($this->root . '/second.json', '{"name":"Second"}');
        file_put_contents($this->root . '/private', 'keep');
        $files = ['first.json' => $this->root . '/first.json', 'second.json' => $this->root . '/second.json'];
        $versions = new ExportVersions($this->root);
        $id = $versions->save('contact', $files, 2);
        $directory = $this->directory($id);
        unlink($directory . '/manifest.json');
        file_put_contents($directory . '/files/first.json', 'incomplete');
        unlink($directory . '/files/second.json');
        symlink($this->root . '/private', $directory . '/files/second.json');
        try {
            $versions->save('contact', $files, 2);
            self::fail('An unsafe second output must fail before publishing the version.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Invalid export file path.', $exception->getMessage());
        }
        self::assertSame(file_get_contents($files['first.json']), file_get_contents($directory . '/files/first.json'));
        self::assertFileDoesNotExist($directory . '/manifest.json');
        self::assertSame([], $versions->all('contact'));
        self::assertSame('keep', file_get_contents($this->root . '/private'));
        unlink($directory . '/files/second.json');
        self::assertSame($id, $versions->save('contact', $files, 2));
        self::assertSame([$id], array_column($versions->all('contact'), 'id'));
        foreach ($files as $name => $source) {
            self::assertSame(file_get_contents($source), file_get_contents($directory . '/files/' . $name));
        }
    }

    public function testPruningVersionDoesNotFollowSymlinksOutsideItsDirectory(): void
    {
        file_put_contents($this->root . '/source.json', '{"name":"Old"}');
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/private', 'keep');
        $versions = new ExportVersions($this->root);
        $files = ['entries.json' => $this->root . '/source.json'];
        $old = $versions->save('contact', $files, 1);
        symlink($this->root . '/outside', $this->directory($old) . '/files/link');
        file_put_contents($this->root . '/source.json', '{"name":"New"}');
        $new = $versions->save('contact', $files, 1);
        self::assertNotSame($old, $new);
        self::assertDirectoryDoesNotExist($this->directory($old));
        self::assertSame([$new], array_column($versions->all('contact'), 'id'));
        self::assertSame('{"name":"New"}', file_get_contents($this->directory($new) . '/files/entries.json'));
        self::assertDirectoryExists($this->root . '/outside');
        self::assertSame('keep', file_get_contents($this->root . '/outside/private'));
    }
}
