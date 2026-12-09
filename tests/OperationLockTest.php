<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\OperationLock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OperationLockTest extends TestCase
{
    use MonitoringFixture;

    public function testOperationsCanRunTogetherButBackupsRequireExclusiveAccess(): void
    {
        $first = OperationLock::acquire($this->root, false);
        $second = OperationLock::acquire($this->root, false, 0);
        try {
            try {
                OperationLock::acquire($this->root, true, 0.1);
                self::fail('A backup must wait until all active operations finish.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('busy', $exception->getMessage());
            }
        } finally {
            $first->release();
            $second->release();
        }
        $backup = OperationLock::acquire($this->root, true, 0);
        try {
            $this->expectException(RuntimeException::class);
            OperationLock::acquire($this->root, false, 0);
        } finally {
            $backup->release();
        }
    }

    public function testExplicitReleaseIsIdempotentWhileLockObjectRemainsAlive(): void
    {
        $first = OperationLock::acquire($this->root, true, 0);
        $first->release();
        $first->release();
        $second = OperationLock::acquire($this->root, true, 0);
        try {
            self::assertNotSame($first, $second);
        } finally {
            $second->release();
        }
    }

    public function testSymlinkOperationLockIsRejectedWithoutTouchingItsTarget(): void
    {
        file_put_contents($this->root . '/private', 'keep');
        symlink($this->root . '/private', $this->root . '/storage/runtime/operations.lock');
        try {
            OperationLock::acquire($this->root, true, 0);
            self::fail('A symlink must not be used as the application lock.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid operation lock path.', $exception->getMessage());
        }
        self::assertSame('keep', file_get_contents($this->root . '/private'));
        self::assertTrue(is_link($this->root . '/storage/runtime/operations.lock'));
    }
}
