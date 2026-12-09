<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\UploadFileCleaner;
use PHPUnit\Framework\TestCase;

final class UploadFileCleanerTest extends TestCase
{
    public function testEmptyUploadDirectoryDoesNotDeleteFilesInWorkingDirectory(): void
    {
        $path = tempnam((string) getcwd(), 'formflow-cleaner-');
        self::assertNotFalse($path);

        try {
            UploadFileCleaner::deletePayloadUploads([
                'attachment' => ['type' => 'upload', 'stored_name' => basename($path)],
            ], '');

            $this->assertFileExists($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testTraversalCannotDeleteFileOutsideUploadDirectory(): void
    {
        $root = sys_get_temp_dir() . '/formflow-cleaner-' . bin2hex(random_bytes(6));
        mkdir($root . '/uploads', 0700, true);
        file_put_contents($root . '/secret', 'keep');
        file_put_contents($root . '/uploads/valid', 'delete');
        try {
            UploadFileCleaner::deletePayloadUploads([
                'malicious' => ['type' => 'upload', 'stored_name' => '../secret'],
                'valid' => ['type' => 'upload', 'stored_name' => 'valid'],
            ], $root . '/uploads');
            self::assertFileExists($root . '/secret');
            self::assertSame('keep', file_get_contents($root . '/secret'));
            self::assertFileDoesNotExist($root . '/uploads/valid');
        } finally {
            foreach ([$root . '/secret', $root . '/uploads/valid'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($root . '/uploads');
            rmdir($root);
        }
    }

    public function testSymlinkCannotDeleteTargetOutsideUploadDirectory(): void
    {
        $root = sys_get_temp_dir() . '/formflow-cleaner-' . bin2hex(random_bytes(6));
        mkdir($root . '/uploads', 0700, true);
        file_put_contents($root . '/secret', 'keep');
        symlink($root . '/secret', $root . '/uploads/link');
        file_put_contents($root . '/uploads/valid', 'delete');
        try {
            UploadFileCleaner::deletePayloadUploads([
                'malicious' => ['type' => 'upload', 'stored_name' => 'link'],
                'valid' => ['type' => 'upload', 'stored_name' => 'valid'],
            ], $root . '/uploads');
            self::assertFileExists($root . '/secret');
            self::assertSame('keep', file_get_contents($root . '/secret'));
            self::assertTrue(is_link($root . '/uploads/link'));
            self::assertFileDoesNotExist($root . '/uploads/valid');
        } finally {
            unlink($root . '/uploads/link');
            foreach ([$root . '/secret', $root . '/uploads/valid'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($root . '/uploads');
            rmdir($root);
        }
    }

    public static function invalidStoredNames(): iterable
    {
        yield 'integer' => [1];
        yield 'boolean' => [true];
        yield 'array' => [['name' => '1']];
        yield 'object' => [(object) ['name' => '1']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidStoredNames')]
    public function testMalformedStoredNameCannotDeleteUnrelatedFileOrBlockCleanup(mixed $name): void
    {
        $root = sys_get_temp_dir() . '/formflow-cleaner-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/1', 'keep');
        file_put_contents($root . '/valid', 'delete');
        try {
            UploadFileCleaner::deletePayloadUploads([
                'malformed' => ['type' => 'upload', 'stored_name' => $name],
                'valid' => ['type' => 'upload', 'stored_name' => 'valid'],
            ], $root);
            self::assertFileExists($root . '/1');
            self::assertSame('keep', file_get_contents($root . '/1'));
            self::assertFileDoesNotExist($root . '/valid');
        } finally {
            foreach (glob($root . '/*') as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public function testInternalSymlinkCannotDeleteAnotherUploadsTarget(): void
    {
        $root = sys_get_temp_dir() . '/formflow-cleaner-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/target', 'keep');
        file_put_contents($root . '/valid', 'delete');
        symlink($root . '/target', $root . '/link');
        try {
            UploadFileCleaner::deletePayloadUploads([
                'linked' => ['type' => 'upload', 'stored_name' => 'link'],
                'valid' => ['type' => 'upload', 'stored_name' => 'valid'],
            ], $root);
            self::assertFileExists($root . '/target');
            self::assertSame('keep', file_get_contents($root . '/target'));
            self::assertFalse(is_link($root . '/link'));
            self::assertFileDoesNotExist($root . '/valid');
        } finally {
            foreach (glob($root . '/*') as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }
}
