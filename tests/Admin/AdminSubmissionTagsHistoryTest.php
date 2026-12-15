<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\SqliteAuditLogRepository;
use formflow\SqliteSubmissionRepository;
use formflow\Tests\Fakes\FakeMailSender;

final class AdminSubmissionTagsHistoryTest extends AdminTestCase
{
    public function testDashboardFiltersByTagAndKeepsTheFilterInLinks(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $a = $submissions->create('contact', ['name' => 'Ada'], null);
        $b = $submissions->create('contact', ['name' => 'Bobby'], null);
        $submissions->updateInternalNotes($a, '', ['urgent']);
        $submissions->updateInternalNotes($b, '', ['later']);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);

        $_GET = ['tag' => 'urgent'];
        $body = $controller->handle('admin')['body'];

        self::assertStringContainsString('href="/admin/submissions/' . $a . '"', $body);
        self::assertStringNotContainsString('href="/admin/submissions/' . $b . '"', $body);
        self::assertStringContainsString('name="tag" placeholder="urgent" value="urgent"', $body);
        self::assertStringContainsString('export?', $body);
        self::assertStringContainsString('tag=urgent', $body);
    }

    public function testBulkTagRequiresCsrfAddsAndRemovesTagsAndWritesAuditAndHistory(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $a = $submissions->create('contact', ['name' => 'Ada'], null);
        $b = $submissions->create('contact', ['name' => 'Bob'], null);
        $submissions->updateInternalNotes($b, 'note', ['vip']);
        $audit = new SqliteAuditLogRepository(':memory:');
        $controller = $this->makeController(['203.0.113.10'], $submissions, auditLog: $audit);
        $this->login($controller);
        $controller->handle('admin');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['bulk_action' => 'tag_add', 'bulk_tag' => 'vip', 'submission_ids' => [(string) $a, (string) $b], 'csrf_token' => 'wrong'];
        self::assertSame(419, $controller->handle('admin/submissions/bulk')['status']);
        self::assertNull($submissions->find($a)['internal_tags']);

        $_POST['csrf_token'] = $token;
        self::assertSame(302, $controller->handle('admin/submissions/bulk')['status']);
        self::assertSame(['vip'], json_decode($submissions->find($a)['internal_tags'], true));
        self::assertSame(['vip'], json_decode($submissions->find($b)['internal_tags'], true));
        self::assertSame('note', $submissions->find($b)['internal_notes']);
        self::assertCount(1, $submissions->history($a));
        self::assertSame([], $submissions->history($b), 'Unchanged rows are not logged.');
        self::assertSame('tags', $submissions->history($a)[0]['event']);
        self::assertSame('admin', $submissions->history($a)[0]['actor']);
        $actions = array_column($audit->list(), 'action');
        self::assertContains('submissions.bulk_tag_add', $actions);

        $_POST['bulk_action'] = 'tag_remove';
        $controller->handle('admin/submissions/bulk');
        self::assertSame([], json_decode($submissions->find($a)['internal_tags'], true));
        self::assertContains('submissions.bulk_tag_remove', array_column($audit->list(), 'action'));
    }

    public function testBulkTagRejectsInvalidTagsWithoutChangingAnything(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $a = $submissions->create('contact', ['name' => 'Ada'], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);
        $controller->handle('admin');
        $token = $this->csrfToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';

        foreach (['', '   ', str_repeat('x', 41), 'a,b', "bad\ntag"] as $tag) {
            $_POST = ['bulk_action' => 'tag_add', 'bulk_tag' => $tag, 'submission_ids' => [(string) $a], 'csrf_token' => $token];
            self::assertSame(422, $controller->handle('admin/submissions/bulk')['status'], json_encode($tag));
        }
        self::assertNull($submissions->find($a)['internal_tags']);
    }

    public function testStatusAndNoteChangesAreAttributedToTheAdminAndShownOnTheDetailPage(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $id = $submissions->create('contact', ['name' => 'Ada', 'email' => 'ada@example.com'], null, 'failed');
        $controller = $this->makeController(['203.0.113.10'], $submissions, forms: ['contact' => ['recipient' => 'hello@example.com', 'subject' => 'Contact']], mailSender: new FakeMailSender());
        $this->login($controller);
        $controller->handle('admin/submissions/' . $id);
        $token = $this->csrfToken();
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $post = static function (array $data) use ($token): void {
            $_POST = $data + ['csrf_token' => $token];
        };

        $post(['action' => 'internal_notes', 'internal_tags' => 'lead', 'internal_notes' => '<b>call</b>']);
        $controller->handle('admin/submissions/' . $id . '/action');
        $post(['action' => 'internal_notes', 'internal_tags' => 'lead', 'internal_notes' => '<b>call</b>']);
        $controller->handle('admin/submissions/' . $id . '/action');
        $post(['action' => 'review']);
        $controller->handle('admin/submissions/' . $id . '/action');
        $post(['action' => 'publication_approval', 'approval' => 'approved']);
        $controller->handle('admin/submissions/' . $id . '/action');
        $post(['action' => 'resend']);
        $controller->handle('admin/submissions/' . $id . '/action');

        $events = array_column($submissions->history($id), 'event');
        self::assertSame(['notes', 'reviewed', 'approval', 'status'], $events, 'The no-op second save is not logged.');
        self::assertSame('pending -> approved', $submissions->history($id)[2]['detail']);
        self::assertSame('failed -> sent', $submissions->history($id)[3]['detail']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $body = $controller->handle('admin/submissions/' . $id)['body'];
        self::assertStringContainsString('History', $body);
        self::assertStringContainsString('pending -&gt; approved', $body);
        self::assertStringContainsString('failed -&gt; sent', $body);
        self::assertStringContainsString('>admin<', $body);
        self::assertStringNotContainsString('<b>call</b>', $body, 'Note text is never copied into the history.');
    }

    public function testBulkReviewIsRecordedInHistory(): void
    {
        $submissions = new SqliteSubmissionRepository(':memory:');
        $a = $submissions->create('contact', ['name' => 'Ada'], null);
        $controller = $this->makeController(['203.0.113.10'], $submissions);
        $this->login($controller);
        $controller->handle('admin');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['bulk_action' => 'review', 'submission_ids' => [(string) $a], 'csrf_token' => $this->csrfToken()];
        $controller->handle('admin/submissions/bulk');

        self::assertSame(['reviewed'], array_column($submissions->history($a), 'event'));
    }
}
