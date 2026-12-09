<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportTriggerController;
use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\TestCase;

final class ExportTriggerControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST');
    }

    public function testRequiresPostAndCorrectPerFormTokenBeforeOpeningQueue(): void
    {
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST=example-webhook-token');
        $repository = new SqliteSubmissionRepository(':memory:');
        $opened = 0;
        $controller = new ExportTriggerController(
            static fn (): array => ['directory' => ['export' => ['enabled' => true, 'fields' => ['name'], 'triggers' => ['webhook'], 'webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_TEST']]],
            function () use ($repository, &$opened): SqliteSubmissionRepository { $opened++; return $repository; }
        );
        self::assertSame(405, $controller->handle('directory', 'GET', 'Bearer example-webhook-token')->status);
        self::assertSame(401, $controller->handle('directory', 'POST', 'Bearer wrong')->status);
        self::assertSame(401, $controller->handle('missing', 'POST', 'Bearer example-webhook-token')->status);
        self::assertSame(0, $opened);
        $response = $controller->handle('directory', 'POST', 'Bearer example-webhook-token');
        self::assertSame(202, $response->status);
        self::assertSame(['queued' => true], $response->body);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertSame(1, $repository->exportChanges('directory')['webhook_revision']);
        $controller->handle('directory', 'POST', 'Bearer example-webhook-token');
        self::assertSame(2, $repository->exportChanges('directory')['webhook_revision']);
    }

    public function testUnavailableStorageReturns503AndNeverRecreatesIt(): void
    {
        $controller = new ExportTriggerController(static function (): array { throw new \RuntimeException('private-secret'); }, static function (): never { throw new \LogicException('Queue must not open'); });
        $response = $controller->handle('directory', 'POST', 'Bearer token');
        self::assertSame(503, $response->status);
        self::assertStringNotContainsString('private-secret', json_encode($response->body));
    }
}
