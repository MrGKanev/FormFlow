<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AuditLogRepositoryInterface;
use formflow\MailSenderInterface;
use formflow\SubmissionHistoryRepositoryInterface;
use formflow\SubmissionRepositoryInterface;
use formflow\SubmissionNotesRepositoryInterface;
use formflow\WebhookDeliveryRepositoryInterface;
final class AdminSubmissionController
{
    private const PER_PAGE = 20;

    private readonly AdminSubmissionService $service;

    /** @param array<string, array<string, mixed>> $forms */
    public function __construct(
        private readonly SubmissionRepositoryInterface $submissions,
        ?MailSenderInterface $mailSender,
        private readonly array $forms,
        private readonly ?WebhookDeliveryRepositoryInterface $webhookDeliveries,
        private readonly string $uploadDirectory,
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminAuth $auth,
        private readonly AdminViewRenderer $renderer
    ) {
        $this->service = new AdminSubmissionService($submissions, $mailSender, $forms);
    }

    /** @return array<string, mixed> */
    public function dashboard(): array
    {
        [$formId, $status, $search, $dateFrom, $dateTo, $perPage, $tag] = $this->filters($_GET);
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $submissions = $this->submissions->findPaginated($formId, $status, $page, $perPage, $search, $dateFrom, $dateTo, $tag);
        $total = $this->submissions->count($formId, $status, $search, $dateFrom, $dateTo, $tag);

        return $this->htmlResponse(200, $this->renderer->render('dashboard', [
            'submissions' => $submissions,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'formId' => $formId,
            'status' => $status,
            'search' => $search,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'tag' => $tag,
            'analytics' => $this->submissions->analytics(),
            'containerClass' => 'admin-wide',
        ], 'Submissions'));
    }

    /** @return array<string, mixed> */
    public function detail(int $id): array
    {
        $submission = $this->submissions->find($id);

        if ($submission === null) {
            return $this->htmlResponse(404, '<h1>Submission not found</h1>');
        }

        return $this->htmlResponse(200, $this->renderer->render(
            'submission',
            [
                'submission' => $submission,
                'history' => $this->historyFor($id),
            ],
            'Submission #' . $id
        ));
    }

    /** @return array<string, mixed> */
    public function download(int $id, string $field): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            return $this->htmlResponse(405, '<h1>Method not allowed</h1>');
        }

        $submission = $this->submissions->find($id);

        if ($submission === null) {
            return $this->htmlResponse(404, '<h1>Submission not found</h1>');
        }

        $payload = json_decode((string) $submission['payload'], true);
        $upload = is_array($payload) && is_array($payload[$field] ?? null) ? $payload[$field] : null;

        if ($upload === null || ($upload['type'] ?? null) !== 'upload') {
            return $this->htmlResponse(404, '<h1>Upload not found</h1>');
        }

        $storedName = $this->uploadStoredName($upload);
        $path = $storedName === null ? null : $this->uploadedFilePath($storedName);

        if ($path === null || !is_file($path)) {
            return $this->htmlResponse(404, '<h1>Upload file not found</h1>');
        }

        $originalName = trim((string) ($upload['original_name'] ?? 'upload'));
        $originalName = $originalName !== '' ? basename($originalName) : 'upload';
        $originalName = preg_replace('/[\x00-\x1F\x7F]/', '_', $originalName) ?? 'upload';
        $mimeType = trim((string) ($upload['mime_type'] ?? 'application/octet-stream'));

        if (preg_match('~^[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+$~D', $mimeType) !== 1) {
            $mimeType = 'application/octet-stream';
        }
        $this->recordAudit('submission.upload_download', 'Downloaded upload "' . $field . '" from submission #' . $id . '.');

        return [
            'status' => 200,
            'body' => (string) file_get_contents($path),
            'redirect' => null,
            'headers' => [
                'Content-Type' => $mimeType,
                'Content-Disposition' => 'attachment; filename="' . addcslashes($originalName, "\\\"") . '"',
                'X-Content-Type-Options' => 'nosniff',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function action(int $id): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return $this->htmlResponse(405, '<h1>Method not allowed</h1>');
        }

        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(419, '<h1>Invalid CSRF token.</h1>');
        }

        $submission = $this->submissions->find($id);

        if ($submission === null) {
            return $this->htmlResponse(404, '<h1>Submission not found</h1>');
        }

        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'internal_notes') {
            if (!$this->submissions instanceof SubmissionNotesRepositoryInterface) {
                return $this->htmlResponse(503, '<h1>Internal notes are unavailable.</h1>');
            }
            if (!is_string($_POST['internal_notes'] ?? null) || !is_string($_POST['internal_tags'] ?? null)) {
                return $this->htmlResponse(422, '<h1>Invalid notes or tags.</h1>');
            }
            try {
                ['notes' => $notes, 'tags' => $tags] = \formflow\SubmissionNotes::parse($_POST['internal_notes'], $_POST['internal_tags']);
            } catch (\InvalidArgumentException) {
                $submission['internal_notes'] = trim($_POST['internal_notes']);
                $submission['internal_tags'] = json_encode(array_values(array_filter(array_map('trim', explode(',', $_POST['internal_tags'])), static fn (string $tag): bool => $tag !== '')), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                return $this->htmlResponse(422, $this->renderer->render('submission', ['submission' => $submission, 'history' => $this->historyFor($id), 'error' => 'Use up to 10 tags of 40 characters and notes of up to 5,000 characters.'], 'Submission #' . $id));
            }
            $this->submissions->updateInternalNotes($id, $notes, $tags);
            $this->recordNotesHistory($id, $submission, $notes, $tags);
            $this->recordAudit('submission.internal_notes', 'Updated internal notes and tags for submission #' . $id . '.');
            return ['status' => 302, 'body' => '', 'redirect' => '/admin/submissions/' . $id];
        }

        if ($action === 'publication_approval') {
            if (!$this->submissions instanceof \formflow\SubmissionApprovalRepositoryInterface) {
                return $this->htmlResponse(503, '<h1>Publication approval is unavailable.</h1>');
            }
            $approval = $_POST['approval'] ?? '';
            if (!is_string($approval) || !in_array($approval, ['pending', 'approved', 'rejected'], true)) {
                return $this->htmlResponse(422, '<h1>Invalid publication approval.</h1>');
            }
            $previousApproval = (string) ($submission['publication_approval'] ?? 'pending');
            $this->submissions->setApproval($id, $approval);
            if ($previousApproval !== $approval) {
                $this->recordHistory($id, 'approval', $previousApproval . ' -> ' . $approval);
            }
            $this->recordAudit('submission.publication_approval', 'Set submission #' . $id . ' publication approval to ' . $approval . '.');
            return ['status' => 302, 'body' => '', 'redirect' => '/admin/submissions/' . $id];
        }

        if ($action === 'review') {
            $this->submissions->markReviewed($id);
            $this->recordHistory($id, 'reviewed', 'Marked reviewed.');
            $this->recordAudit('submission.review', 'Marked submission #' . $id . ' reviewed.');

            return ['status' => 302, 'body' => '', 'redirect' => '/admin/submissions/' . $id];
        }

        if ($action === 'delete') {
            $this->submissions->delete($id);
            $this->recordAudit('submission.delete', 'Deleted submission #' . $id . '.');

            return ['status' => 302, 'body' => '', 'redirect' => '/admin'];
        }

        if ($action === 'resend') {
            $error = $this->service->resend($submission);
            $this->recordStatusChange($id, (string) $submission['status']);

            if ($error !== null) {
                $this->recordAudit('submission.resend_failed', 'Resend failed for submission #' . (int) $submission['id'] . '.');

                return $this->htmlResponse(422, $this->renderer->render(
                    'submission',
                    ['submission' => $this->submissions->find($id) ?? $submission, 'history' => $this->historyFor($id), 'error' => $error],
                    'Submission #' . $id
                ));
            }

            $this->recordAudit('submission.resend', 'Resent submission #' . (int) $submission['id'] . '.');

            return ['status' => 302, 'body' => '', 'redirect' => '/admin/submissions/' . $id];
        }

        return $this->htmlResponse(422, '<h1>Unknown submission action.</h1>');
    }

    /** @return array<string, mixed> */
    public function export(): array
    {
        [$formId, $status, $search, $dateFrom, $dateTo, , $tag] = $this->filters($_GET);
        $rows = $this->submissions->iterateForExport($formId, $status, $search, $dateFrom, $dateTo, $tag);
        $this->recordAudit('submissions.export', 'Started streaming submission export.');

        return $this->streamCsvResponse($rows);
    }

    /** @return array<string, mixed> */
    public function bulkAction(): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return $this->htmlResponse(405, '<h1>Method not allowed</h1>');
        }

        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(419, '<h1>Invalid CSRF token.</h1>');
        }

        $ids = $this->service->selectedIds($_POST['submission_ids'] ?? []);
        $action = (string) ($_POST['bulk_action'] ?? '');

        if ($ids === []) {
            return ['status' => 302, 'body' => '', 'redirect' => '/admin'];
        }

        if ($action === 'export') {
            $rows = $this->submissions->findByIds($ids);
            $this->recordAudit('submissions.bulk_export', 'Exported ' . count($rows) . ' selected submissions.');

            return $this->csvResponse($rows, 'formflow-selected-submissions.csv');
        }

        if ($action === 'tag_add' || $action === 'tag_remove') {
            return $this->bulkTag($ids, $action === 'tag_add');
        }

        // Fetch the selected rows once. The previous per-ID find() produced an
        // unnecessary N+1 read pattern for every bulk action.
        $selectedSubmissions = $this->submissions->findByIds($ids);

        if ($action === 'review') {
            $this->submissions->markReviewedMany(array_column($selectedSubmissions, 'id'));
            foreach ($selectedSubmissions as $submission) {
                $this->recordHistory((int) $submission['id'], 'reviewed', 'Marked reviewed.');
            }
        }

        if ($action === 'delete') {
            $this->submissions->deleteMany(array_column($selectedSubmissions, 'id'));
        }

        foreach ($selectedSubmissions as $submission) {
            $id = (int) $submission['id'];

            if ($action === 'resend' && (string) $submission['status'] === 'failed') {
                $this->service->resend($submission);
                $this->recordStatusChange($id, (string) $submission['status']);
            }
        }

        $this->recordAudit('submissions.bulk_' . $action, 'Ran bulk action on ' . count($ids) . ' submissions.');

        return ['status' => 302, 'body' => '', 'redirect' => '/admin'];
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function bulkTag(array $ids, bool $add): array
    {
        if (!$this->submissions instanceof SubmissionNotesRepositoryInterface) {
            return $this->htmlResponse(503, '<h1>Internal tags are unavailable.</h1>');
        }

        try {
            $tag = \formflow\SubmissionNotes::parseTag(is_string($_POST['bulk_tag'] ?? null) ? $_POST['bulk_tag'] : '');
        } catch (\InvalidArgumentException) {
            return $this->htmlResponse(422, '<h1>Enter one tag of up to 40 characters without commas.</h1>');
        }

        $changed = $this->submissions->changeTag($ids, $tag, $add);
        foreach ($changed as $changedId) {
            $this->recordHistory($changedId, 'tags', ($add ? 'Added' : 'Removed') . ' tag "' . $tag . '".');
        }
        $this->recordAudit(
            $add ? 'submissions.bulk_tag_add' : 'submissions.bulk_tag_remove',
            ($add ? 'Added' : 'Removed') . ' tag "' . $tag . '" on ' . count($changed) . ' of ' . count($ids) . ' selected submissions.'
        );

        return ['status' => 302, 'body' => '', 'redirect' => '/admin'];
    }

    /** @return array<string, mixed> */
    public function delivery(): array
    {
        $perPage = 50;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        return $this->htmlResponse(200, $this->renderer->render('delivery', [
            'entries' => $this->submissions->deliveryLog($perPage, $offset),
            'webhookEntries' => $this->webhookDeliveries?->deliveryLog($perPage, $offset) ?? [],
            'page' => $page,
            'perPage' => $perPage,
            'total' => max($this->submissions->deliveryLogCount(), $this->webhookDeliveries?->deliveryLogCount() ?? 0),
        ], 'Delivery log'));
    }

    /** @return array<string, mixed> */
    public function replayWebhook(int $id): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return $this->htmlResponse(405, '<h1>Method not allowed</h1>');
        }

        if (!$this->verifyCsrfToken()) {
            return $this->htmlResponse(419, '<h1>Invalid CSRF token.</h1>');
        }

        $replayId = $this->webhookDeliveries?->replay($id);

        if ($replayId === null) {
            return $this->htmlResponse(422, '<h1>This delivery cannot be replayed.</h1>');
        }

        $this->recordAudit('webhook.replay', 'Queued webhook delivery #' . $id . ' as #' . $replayId . '.');

        return ['status' => 302, 'body' => '', 'redirect' => '/admin/delivery'];
    }

    /** @return array<string, mixed> */
    public function analytics(): array
    {
        $days = (int) ($_GET['days'] ?? 30);
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $formId = trim((string) ($_GET['form_id'] ?? ''));
        $formId = $formId !== '' ? $formId : null;

        $analytics = $this->submissions->analyticsOverview($days, $formId);
        if (($_GET['format'] ?? '') === 'csv') {
            $csv = fopen('php://temp', 'r+');
            if ($csv === false) {
                return $this->htmlResponse(500, 'Unable to export CSV.');
            }
            fputcsv($csv, ['form_id', 'total', 'accepted', 'unique_emails', 'sent'], ',', '"', '');
            foreach ($analytics['forms'] as $row) {
                fputcsv($csv, array_map($this->csvSafeCell(...), [
                    $row['form_id'], $row['total'], $row['accepted'], $row['unique_emails'], $row['sent'],
                ]), ',', '"', '');
            }
            rewind($csv);
            $body = (string) stream_get_contents($csv);
            fclose($csv);
            $this->recordAudit('analytics.export', 'Exported analytics for the last ' . $days . ' days.');
            return ['status' => 200, 'body' => $body, 'redirect' => null, 'headers' => [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="formflow-analytics.csv"',
            ]];
        }

        return $this->htmlResponse(200, $this->renderer->render('analytics', [
            'analytics' => $analytics,
            'days' => $days,
            'formId' => $formId,
            'forms' => array_keys($this->forms),
        ], 'Analytics'));
    }

    private function csvSafeCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        return str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    private function csvResponse(array $rows, string $filename = 'formflow-submissions.csv'): array
    {
        $csv = fopen('php://temp', 'r+');

        if ($csv === false) {
            return $this->htmlResponse(500, '<h1>Unable to export CSV.</h1>');
        }

        fputcsv($csv, ['id', 'form_id', 'status', 'created_at', 'sent_at', 'reviewed_at', 'error_message', 'payload_json'], ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($csv, array_map($this->csvSafeCell(...), [
                $row['id'] ?? '',
                $row['form_id'] ?? '',
                $row['status'] ?? '',
                $row['created_at'] ?? '',
                $row['sent_at'] ?? '',
                $row['reviewed_at'] ?? '',
                $row['error_message'] ?? '',
                $row['payload'] ?? '',
            ]), ',', '"', '');
        }

        rewind($csv);
        $body = stream_get_contents($csv);
        fclose($csv);

        return [
            'status' => 200,
            'body' => (string) $body,
            'redirect' => null,
            'headers' => [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ],
        ];
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return array<string, mixed>
     * @return array{status: int, body: mixed, redirect?: string|null, headers?: array<string, string>}
     */
    private function streamCsvResponse(iterable $rows): array
    {
        return [
            'status' => 200,
            'body' => static function () use ($rows): void {
                $output = fopen('php://output', 'w');
                if ($output === false) {
                    return;
                }
                fputcsv($output, ['id', 'form_id', 'status', 'created_at', 'sent_at', 'reviewed_at', 'error_message', 'payload_json'], ',', '"', '');
                foreach ($rows as $row) {
                    fputcsv($output, array_map(static function (mixed $value): mixed {
                        return is_string($value) && $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
                    }, [$row['id'] ?? '', $row['form_id'] ?? '', $row['status'] ?? '', $row['created_at'] ?? '', $row['sent_at'] ?? '', $row['reviewed_at'] ?? '', $row['error_message'] ?? '', $row['payload'] ?? '']), ',', '"', '');
                }
                fclose($output);
            },
            'redirect' => null,
            'headers' => [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="formflow-submissions.csv"',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: string|null, 4: string|null, 5: int, 6: string|null}
     */
    private function filters(array $source): array
    {
        $formId = isset($source['form_id']) && $source['form_id'] !== '' ? (string) $source['form_id'] : null;
        $status = isset($source['status']) && $source['status'] !== '' ? (string) $source['status'] : null;
        $search = isset($source['q']) && trim((string) $source['q']) !== '' ? trim((string) $source['q']) : null;
        $dateFrom = isset($source['date_from']) && trim((string) $source['date_from']) !== '' ? trim((string) $source['date_from']) : null;
        $dateTo = isset($source['date_to']) && trim((string) $source['date_to']) !== '' ? trim((string) $source['date_to']) : null;
        $perPage = (int) ($source['per_page'] ?? self::PER_PAGE);

        if (!in_array($perPage, [20, 50, 100], true)) {
            $perPage = self::PER_PAGE;
        }

        $tag = isset($source['tag']) && is_string($source['tag']) && trim($source['tag']) !== '' ? trim($source['tag']) : null;

        return [$formId, $status, $search, $dateFrom, $dateTo, $perPage, $tag];
    }

    /** @param array<string, mixed> $upload */
    private function uploadStoredName(array $upload): ?string
    {
        $storedName = trim((string) ($upload['stored_name'] ?? ''));

        if ($storedName === '' && isset($upload['relative_path'])) {
            $storedName = basename((string) $upload['relative_path']);
        }

        if ($storedName === '' || $storedName !== basename($storedName)) {
            return null;
        }

        return $storedName;
    }

    private function uploadedFilePath(string $storedName): ?string
    {
        if ($this->uploadDirectory === '') {
            return null;
        }

        $uploadRoot = realpath($this->uploadDirectory);

        if ($uploadRoot === false || !is_dir($uploadRoot)) {
            return null;
        }
        $realPath = realpath($uploadRoot . DIRECTORY_SEPARATOR . $storedName);

        if ($realPath === false || !$this->pathIsWithin($realPath, $uploadRoot)) {
            return null;
        }

        return $realPath;
    }

    private function pathIsWithin(string $path, string $root): bool
    {
        $realRoot = realpath($root) ?: $root;
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        $root = rtrim($realRoot, DIRECTORY_SEPARATOR);

        return $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    private function verifyCsrfToken(): bool
    {
        return hash_equals(
            (string) ($_SESSION['csrf_token'] ?? ''),
            (string) ($_POST['csrf_token'] ?? '')
        );
    }

    /** @return list<array{actor: string, event: string, detail: string, created_at: string}> */
    private function historyFor(int $submissionId): array
    {
        return $this->submissions instanceof SubmissionHistoryRepositoryInterface ? $this->submissions->history($submissionId) : [];
    }

    private function recordHistory(int $submissionId, string $event, string $detail): void
    {
        if ($this->submissions instanceof SubmissionHistoryRepositoryInterface) {
            $this->submissions->recordHistory($submissionId, $this->auth->username(), $event, $detail);
        }
    }

    private function recordStatusChange(int $submissionId, string $previousStatus): void
    {
        $current = (string) ($this->submissions->find($submissionId)['status'] ?? $previousStatus);
        if ($current !== $previousStatus) {
            $this->recordHistory($submissionId, 'status', $previousStatus . ' -> ' . $current);
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param list<string> $tags
     */
    private function recordNotesHistory(int $submissionId, array $before, string $notes, array $tags): void
    {
        $oldTags = json_decode((string) ($before['internal_tags'] ?? '[]'), true);
        $oldTags = is_array($oldTags) ? array_values(array_filter($oldTags, 'is_string')) : [];
        $changes = [];

        // Note text is private and may be long, so only the fact of the change is kept.
        if ((string) ($before['internal_notes'] ?? '') !== $notes) {
            $changes[] = 'notes updated';
        }
        if ($oldTags !== $tags) {
            $changes[] = 'tags: ' . implode(', ', $oldTags) . ' -> ' . implode(', ', $tags);
        }
        if ($changes !== []) {
            $this->recordHistory($submissionId, $changes[0] === 'notes updated' ? 'notes' : 'tags', implode('; ', $changes));
        }
    }

    private function recordAudit(string $action, string $detail): void
    {
        $this->auditLog?->record($this->auth->username(), $action, $detail);
    }

    /** @return array{status: int, body: string, redirect: null} */
    private function htmlResponse(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body, 'redirect' => null];
    }
}
