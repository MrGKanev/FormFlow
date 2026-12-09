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

    public function testValidTokenCannotQueueDisabledOrNonWebhookExports(): void
    {
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST=token');
        foreach ([['enabled' => false, 'triggers' => ['webhook']], ['enabled' => true, 'triggers' => ['schedule']]] as $overrides) {
            $controller = new ExportTriggerController(
                static fn (): array => ['directory' => ['export' => $overrides + ['fields' => ['name'], 'webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_TEST']]],
                static function (): never { self::fail('Ineligible exports must not open the queue.'); }
            );
            $response = $controller->handle('directory', 'POST', 'Bearer token');
            self::assertSame(401, $response->status);
            self::assertSame(['error' => 'Unauthorized'], $response->body);
            self::assertSame('no-store', $response->headers['Cache-Control']);
        }
    }

    public function testMissingEnvironmentTokenCannotAuthenticateAnEmptyBearer(): void
    {
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST');
        $controller = new ExportTriggerController(
            static fn (): array => ['directory' => ['export' => ['enabled' => true, 'fields' => ['name'], 'triggers' => ['webhook'], 'webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_TEST']]],
            static function (): never { self::fail('An unavailable token must not open the queue.'); }
        );
        self::assertSame(401, $controller->handle('directory', 'POST', 'Bearer ')->status);
    }

    public function testTokensAndQueuedRevisionsAreIsolatedBetweenForms(): void
    {
        $previous = getenv('FORMFLOW_EXPORT_WEBHOOK_OTHER_TEST');
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST=first-token');
        putenv('FORMFLOW_EXPORT_WEBHOOK_OTHER_TEST=second-token');
        $repository = new SqliteSubmissionRepository(':memory:');
        $opened = 0;
        $config = ['enabled' => true, 'fields' => ['name'], 'triggers' => ['webhook']];
        $controller = new ExportTriggerController(
            static fn (): array => [
                'first' => ['export' => $config + ['webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_TEST']],
                'second' => ['export' => $config + ['webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_OTHER_TEST']],
            ],
            static function () use ($repository, &$opened): SqliteSubmissionRepository { $opened++; return $repository; }
        );
        try {
            self::assertSame(401, $controller->handle('second', 'POST', 'Bearer first-token')->status);
            self::assertSame(401, $controller->handle('first', 'POST', 'Bearer second-token')->status);
            self::assertSame(0, $opened);
            self::assertSame(202, $controller->handle('first', 'POST', 'Bearer first-token')->status);
            self::assertSame(1, $repository->exportChanges('first')['webhook_revision']);
            self::assertSame([], $repository->exportChanges('second'));
            self::assertSame(202, $controller->handle('second', 'POST', 'Bearer second-token')->status);
            self::assertSame(1, $repository->exportChanges('first')['webhook_revision']);
            self::assertSame(1, $repository->exportChanges('second')['webhook_revision']);
        } finally {
            putenv($previous === false ? 'FORMFLOW_EXPORT_WEBHOOK_OTHER_TEST' : 'FORMFLOW_EXPORT_WEBHOOK_OTHER_TEST=' . $previous);
        }
    }

    public function testQueueWriteFailureReturnsSanitizedUnavailableResponse(): void
    {
        putenv('FORMFLOW_EXPORT_WEBHOOK_TEST=private-token');
        $repository = $this->createMock(\formflow\SubmissionApprovalRepositoryInterface::class);
        $repository->expects($this->once())->method('queueExport')->with('directory')->willThrowException(new \RuntimeException('private-token /private/database.sqlite'));
        $controller = new ExportTriggerController(
            static fn (): array => ['directory' => ['export' => ['enabled' => true, 'fields' => ['name'], 'triggers' => ['webhook'], 'webhook_token_env' => 'FORMFLOW_EXPORT_WEBHOOK_TEST']]],
            static fn () => $repository
        );
        $response = $controller->handle('directory', 'POST', 'Bearer private-token');
        self::assertSame(503, $response->status);
        self::assertSame(['error' => 'Export queue is unavailable.'], $response->body);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertStringNotContainsString('private', json_encode($response->toArray(), JSON_THROW_ON_ERROR));
    }
}
