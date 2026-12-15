<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\AutoReplySenderInterface;
use formflow\MailDeliveryWorker;
use formflow\MailRetryRepositoryInterface;
use formflow\MailSenderInterface;
use formflow\SqliteSubmissionRepository;
use formflow\Tests\Fakes\FakeMailSender;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailDeliveryWorkerTest extends TestCase
{
    public function testSendsPendingMailSubmission(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['email' => 'ada@example.com'], null, 'pending_mail');
        $mail = new FakeMailSender();

        $summary = (new MailDeliveryWorker([
            'contact' => [
                'recipient' => 'owner@example.com',
                'subject' => 'Contact',
            ],
        ], $mail, $repository))->process();

        $this->assertSame(['attempted' => 1, 'sent' => 1, 'failed' => 0, 'pending' => 0, 'skipped' => 0], $summary);
        $this->assertSame('sent', $repository->find($id)['status']);
        $this->assertSame('owner@example.com', $mail->sentMessages[0]['recipient']);
    }

    public function testRetryFailedRetriesFailedSubmissionEmail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['email' => 'ada@example.com'], null, 'failed');
        $mail = new FakeMailSender();

        $summary = (new MailDeliveryWorker([
            'contact' => [
                'recipient' => 'owner@example.com',
                'subject' => 'Contact',
            ],
        ], $mail, $repository))->retryFailed();

        $this->assertSame(['attempted' => 1, 'sent' => 1, 'failed' => 0, 'pending' => 0, 'skipped' => 0], $summary);
        $this->assertSame('sent', $repository->find($id)['status']);
        $this->assertSame('owner@example.com', $mail->sentMessages[0]['recipient']);
    }

    public function testRetryFailedLeavesSubmissionFailedWhenRetryFails(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['email' => 'ada@example.com'], null, 'failed');
        $mail = new FakeMailSender();
        $mail->shouldThrow = true;

        $summary = (new MailDeliveryWorker([
            'contact' => [
                'recipient' => 'owner@example.com',
            ],
        ], $mail, $repository))->retryFailed();

        $this->assertSame(['attempted' => 1, 'sent' => 0, 'failed' => 0, 'pending' => 1, 'skipped' => 0], $summary);
        $this->assertSame('failed', $repository->find($id)['status']);
    }

    public function testRetryFailedDoesNotPickUpFreshPendingMail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['email' => 'ada@example.com'], null, 'pending_mail');
        $mail = new FakeMailSender();

        $summary = (new MailDeliveryWorker([
            'contact' => ['recipient' => 'owner@example.com'],
        ], $mail, $repository))->retryFailed();

        $this->assertSame(['attempted' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'skipped' => 0], $summary);
    }

    public function testMarksPendingSubmissionFailedWhenItsFormNoLongerExists(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('retired-form', ['email' => 'ada@example.com'], null, 'pending_mail');
        $mail = new FakeMailSender();

        $summary = (new MailDeliveryWorker([], $mail, $repository))->process();

        $this->assertSame(['attempted' => 1, 'sent' => 0, 'failed' => 1, 'pending' => 0, 'skipped' => 0], $summary);
        $this->assertSame('failed', $repository->find($id)['status']);
        $this->assertSame('Submission form is missing or has no recipient configured.', $repository->find($id)['error_message']);
        $this->assertSame([], $mail->sentMessages);
    }

    public function testConcurrentWorkerRunsDoNotSendTheSamePendingMailTwice(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['email' => 'ada@example.com'], null, 'pending_mail');
        $mail = new FakeMailSender();

        // Simulate a second worker process claiming the row first (e.g. an
        // overlapping cron run), before this worker gets to send it.
        $this->assertTrue($repository->claim($id, 'pending_mail'));

        $summary = (new MailDeliveryWorker([
            'contact' => ['recipient' => 'owner@example.com'],
        ], $mail, $repository))->process();

        $this->assertSame(['attempted' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'skipped' => 0], $summary);
        $this->assertSame([], $mail->sentMessages);
        $this->assertSame('pending_mail', $repository->find($id)['status']);
    }

    public function testAbandonedClaimCanBeReclaimedAfterItGoesStale(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('contact', ['email' => 'ada@example.com'], null, 'pending_mail');

        $this->assertTrue($repository->claim($id, 'pending_mail'));
        $this->assertFalse($repository->claim($id, 'pending_mail'));

        // Back-date the claim to simulate a worker that crashed mid-delivery.
        (new \ReflectionProperty($repository, 'pdo'))->getValue($repository)
            ->prepare('UPDATE submissions SET locked_at = :locked_at WHERE id = :id')
            ->execute(['locked_at' => gmdate('c', time() - 3600), 'id' => $id]);

        $this->assertTrue($repository->claim($id, 'pending_mail'));
    }

    public function testRemovedFormCannotStarveNewPendingMail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $brokenId = $repository->create('removed', [], null, 'pending_mail');
        $goodId = $repository->create('contact', ['name' => 'Ada'], null, 'pending_mail');
        $worker = new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com']], new FakeMailSender(), $repository);

        $worker->process(1);
        $worker->process(1);

        $this->assertSame('failed', $repository->find($brokenId)['status']);
        $this->assertSame('sent', $repository->find($goodId)['status']);
    }

    public function testMalformedPayloadCannotStarveNewPendingMail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $brokenId = $repository->create('contact', [], null, 'pending_mail');
        (new \ReflectionProperty($repository, 'pdo'))->getValue($repository)
            ->prepare('UPDATE submissions SET payload = :payload WHERE id = :id')
            ->execute(['payload' => '{invalid', 'id' => $brokenId]);
        $goodId = $repository->create('contact', ['name' => 'Ada'], null, 'pending_mail');
        $worker = new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com']], new FakeMailSender(), $repository);

        $worker->process(1);
        $worker->process(1);

        $this->assertSame('failed', $repository->find($brokenId)['status']);
        $this->assertSame('Stored submission payload is invalid.', $repository->find($brokenId)['error_message']);
        $this->assertSame('sent', $repository->find($goodId)['status']);
    }

    public function testPermanentlyFailingRetryDoesNotStarveOtherFailedMail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $brokenId = $repository->create('removed', [], null, 'failed');
        $goodId = $repository->create('contact', ['name' => 'Ada'], null, 'failed');
        $worker = new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com']], new FakeMailSender(), $repository);

        $worker->retryFailed(1);
        $worker->retryFailed(1);

        $this->assertSame('failed', $repository->find($brokenId)['status']);
        $this->assertSame('sent', $repository->find($goodId)['status']);
    }

    public function testAutomaticRetriesRotateFailedRowsAndNeverRetrySentMail(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $firstBroken = $repository->create('removed-one', [], null, 'failed');
        $secondBroken = $repository->create('removed-two', [], null, 'failed');
        $goodId = $repository->create('contact', ['name' => 'Ada'], null, 'failed');
        $mail = new FakeMailSender();
        $worker = new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com']], $mail, $repository);

        for ($round = 0; $round < 6; $round++) {
            $worker->process(1);
        }

        $this->assertSame('failed', $repository->find($firstBroken)['status']);
        $this->assertSame('failed', $repository->find($secondBroken)['status']);
        $this->assertSame('sent', $repository->find($goodId)['status']);
        $this->assertCount(1, $mail->sentMessages);
    }

    public function testQueuedDeliveryAlsoSendsConfiguredAutoReply(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $repository->create('contact', ['email' => 'ada@example.com', 'name' => 'Ada'], null, 'pending_mail');
        $mail = new FakeMailSender();

        (new MailDeliveryWorker([
            'contact' => [
                'recipient' => 'owner@example.com',
                'auto_reply' => [
                    'enabled' => true,
                    'subject' => 'Hi {{name}}',
                    'body' => 'Message received.',
                ],
            ],
        ], $mail, $repository))->process();

        $this->assertCount(1, $mail->autoReplies);
        $this->assertSame('Hi Ada', $mail->autoReplies[0]['subject']);
    }

    public function testSuccessfulSmtpIsNotMarkedFailedWhenMarkSentThrows(): void
    {
        $row = ['id' => 1, 'form_id' => 'contact', 'status' => 'pending_mail', 'payload' => '{"name":"Ada"}', 'mail_attempts' => 1];
        $repository = $this->createMock(MailRetryRepositoryInterface::class);
        $repository->method('findDueMail')->willReturn([$row]);
        $repository->expects($this->once())->method('claimMail')->with(1, 'pending_mail', 5, false)->willReturn($row);
        $mail = new FakeMailSender();
        $repository->expects($this->once())->method('markSent')->with(1)->willReturnCallback(static function () use ($mail): never {
            self::assertCount(1, $mail->sentMessages);
            throw new RuntimeException('Database unavailable');
        });
        $repository->expects($this->never())->method('markMailFailed');
        $worker = new MailDeliveryWorker(['contact' => ['recipient' => 'owner@example.com']], $mail, $repository);
        try {
            $worker->process();
            self::fail('Bookkeeping failure must be surfaced.');
        } catch (RuntimeException $exception) {
            self::assertSame('Database unavailable', $exception->getMessage());
            self::assertCount(1, $mail->sentMessages);
        }
    }

    public function testFailedAutoReplyKeepsMainMailSentAndContinuesQueue(): void
    {
        $repository = new SqliteSubmissionRepository(':memory:');
        $first = $repository->create('contact', ['email' => 'first@example.com'], null, 'pending_mail');
        $second = $repository->create('contact', ['email' => 'second@example.com'], null, 'pending_mail');
        $mail = $this->createMockForIntersectionOfInterfaces([MailSenderInterface::class, AutoReplySenderInterface::class]);
        $mail->expects($this->exactly(2))->method('send')->with('owner@example.com', 'Contact', $this->isArray());
        $mail->expects($this->exactly(2))->method('sendAutoReply')->willThrowException(new RuntimeException('Auto reply failed'));
        $worker = new MailDeliveryWorker(['contact' => [
            'recipient' => 'owner@example.com', 'subject' => 'Contact', 'auto_reply' => ['enabled' => true],
        ]], $mail, $repository);
        $log = tempnam(sys_get_temp_dir(), 'formflow-log-');
        self::assertNotFalse($log);
        $previousLog = ini_set('error_log', $log);
        try {
            self::assertSame(['attempted' => 2, 'sent' => 2, 'failed' => 0, 'pending' => 0, 'skipped' => 0], $worker->process());
        } finally {
            ini_set('error_log', (string) $previousLog);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertSame(2, substr_count($logged, 'Auto-reply failed for form "contact": Auto reply failed'));
        foreach ([$first, $second] as $id) {
            self::assertSame('sent', $repository->find($id)['status']);
            self::assertSame(1, $repository->find($id)['mail_attempts']);
        }
        self::assertSame([], $repository->findDueMail());
        self::assertSame(0, $worker->process()['attempted']);
    }
}
