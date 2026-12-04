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
}
