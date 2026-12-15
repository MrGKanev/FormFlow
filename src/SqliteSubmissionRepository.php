<?php

declare(strict_types=1);

namespace formflow;

use PDO;
use RuntimeException;

final class SqliteSubmissionRepository implements MailRetryRepositoryInterface, SubmissionNotesRepositoryInterface, SubmissionApprovalRepositoryInterface, SubmissionHistoryRepositoryInterface
{
    private PDO $pdo;

    public function __construct(string $databasePath, private readonly string $uploadDirectory = '')
    {
        if ($databasePath !== ':memory:') {
            $directory = dirname($databasePath);

            if (
                !is_dir($directory)
                && !mkdir($directory, 0775, true)
                && !is_dir($directory)
            ) {
                throw new RuntimeException('Unable to create the storage directory.');
            }
        }

        $this->pdo = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');

        $this->createSchema();
    }

    public function create(
        string $formId,
        array $payload,
        ?string $ipHash,
        string $status = 'received',
        ?string $country = null,
        ?string $city = null,
        ?string $deliveryRecipient = null
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO submissions (form_id, payload, ip_hash, status, created_at, mail_attempts, mail_retryable, geo_country, geo_city, delivery_recipient)
             VALUES (:form_id, :payload, :ip_hash, :status, :created_at, :mail_attempts, :mail_retryable, :geo_country, :geo_city, :delivery_recipient)'
        );

        $statement->execute([
            'form_id' => $formId,
            'payload' => json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'ip_hash' => $ipHash,
            'geo_country' => $country,
            'geo_city' => $city,
            'delivery_recipient' => $deliveryRecipient,
            'status' => $status,
            'created_at' => Clock::nowIso(),
            'mail_attempts' => in_array($status, ['sent', 'failed'], true) ? 1 : 0,
            'mail_retryable' => $status === 'sent' ? 0 : 1,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateInternalNotes(int $submissionId, string $notes, array $tags): void
    {
        $statement = $this->pdo->prepare('UPDATE submissions SET internal_notes = :notes, internal_tags = :tags WHERE id = :id');
        $statement->execute(['notes' => $notes, 'tags' => json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'id' => $submissionId]);
    }

    public function changeTag(array $submissionIds, string $tag, bool $add): array
    {
        $ids = $this->validIds($submissionIds);
        $changed = [];
        if ($ids === []) {
            return [];
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $select = $this->pdo->prepare('SELECT internal_tags FROM submissions WHERE id = :id');
            $update = $this->pdo->prepare('UPDATE submissions SET internal_tags = :tags WHERE id = :id');
            sort($ids);
            foreach ($ids as $id) {
                $select->execute(['id' => $id]);
                $row = $select->fetch();
                if ($row === false) {
                    continue;
                }
                $decoded = json_decode((string) ($row['internal_tags'] ?? '[]'), true);
                $current = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
                if ($add) {
                    if (in_array($tag, $current, true) || count($current) >= SubmissionNotes::MAX_TAGS) {
                        continue;
                    }
                    $next = [...$current, $tag];
                } else {
                    if (!in_array($tag, $current, true)) {
                        continue;
                    }
                    $next = array_values(array_filter($current, static fn (string $existing): bool => $existing !== $tag));
                }
                $update->execute(['tags' => json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'id' => $id]);
                $changed[] = $id;
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->pdo->exec('ROLLBACK');
            throw $exception;
        }

        return $changed;
    }

    public function recordHistory(int $submissionId, string $actor, string $event, string $detail): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO submission_history (submission_id, actor, event, detail, created_at)
             SELECT :submission_id, :actor, :event, :detail, :created_at WHERE EXISTS (SELECT 1 FROM submissions WHERE id = :submission_id2)'
        );
        $statement->execute([
            'submission_id' => $submissionId,
            'submission_id2' => $submissionId,
            'actor' => mb_substr($actor, 0, 120),
            'event' => mb_substr($event, 0, 60),
            'detail' => mb_substr($detail, 0, 500),
            'created_at' => Clock::nowIso(),
        ]);
    }

    public function history(int $submissionId): array
    {
        $statement = $this->pdo->prepare('SELECT actor, event, detail, created_at FROM submission_history WHERE submission_id = :id ORDER BY id ASC');
        $statement->execute(['id' => $submissionId]);

        return $statement->fetchAll();
    }

    public function claim(int $submissionId, string $expectedStatus, int $staleAfterSeconds = 900): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE submissions
             SET locked_at = :now, mail_attempted_at = :attempted_at,
                 mail_attempts = CASE WHEN status IN (\'sent\', \'received\') THEN 1 ELSE mail_attempts END,
                 mail_retryable = CASE WHEN status IN (\'sent\', \'received\') THEN 1 ELSE mail_retryable END,
                 mail_next_attempt_at = CASE WHEN status IN (\'sent\', \'received\') THEN NULL ELSE mail_next_attempt_at END
             WHERE id = :id
               AND status = :expected_status
               AND (locked_at IS NULL OR locked_at < :stale_cutoff)'
        );

        $statement->execute([
            'now' => Clock::nowIso(),
            'attempted_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'),
            'id' => $submissionId,
            'expected_status' => $expectedStatus,
            'stale_cutoff' => Clock::relativeIso(-max(0, $staleAfterSeconds)),
        ]);

        return $statement->rowCount() > 0;
    }

    public function markSent(int $submissionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE submissions
             SET status = :status, sent_at = :sent_at, error_message = NULL, locked_at = NULL,
                 mail_attempts = MAX(mail_attempts, 1), mail_next_attempt_at = NULL, mail_retryable = 0
             WHERE id = :id'
        );

        $statement->execute([
            'status' => 'sent',
            'sent_at' => Clock::nowIso(),
            'id' => $submissionId,
        ]);
    }

    public function markFailed(int $submissionId, string $errorMessage): void
    {
        $statement = $this->pdo->prepare('SELECT mail_attempts FROM submissions WHERE id = :id');
        $statement->execute(['id' => $submissionId]);
        $attempts = max(1, (int) $statement->fetchColumn());
        $policy = MailRetryPolicy::fromEnvironment();
        $this->markMailFailed(
            $submissionId,
            $errorMessage,
            $attempts < $policy->maxAttempts ? $policy->delay($attempts) : null
        );
    }

    public function markMailFailed(int $submissionId, string $errorMessage, ?int $retryAfterSeconds): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE submissions
             SET status = :status, error_message = :error_message, locked_at = NULL,
                 mail_attempts = MAX(mail_attempts, 1), mail_retryable = :retryable,
                 mail_next_attempt_at = :next_attempt
             WHERE id = :id'
        );
        $statement->execute([
            'status' => 'failed',
            'error_message' => mb_substr($errorMessage, 0, 1000),
            'retryable' => $retryAfterSeconds === null ? 0 : 1,
            'next_attempt' => $retryAfterSeconds === null ? null : Clock::relativeIso(max(0, $retryAfterSeconds)),
            'id' => $submissionId,
        ]);
    }

    public function claimMail(int $submissionId, string $expectedStatus, int $maxAttempts = 5, bool $forceRetry = false): ?array
    {
        if (!in_array($expectedStatus, ['pending_mail', 'failed'], true)) {
            return null;
        }

        $statement = $this->pdo->prepare(
            "UPDATE submissions
             SET locked_at = :now, mail_attempted_at = :attempted_at,
                 mail_attempts = CASE WHEN CAST(:force AS INTEGER) = 1 THEN 1 ELSE mail_attempts + 1 END,
                 mail_next_attempt_at = NULL, mail_retryable = 1
             WHERE id = :id AND status = :expected_status
               AND (locked_at IS NULL OR locked_at < :stale_cutoff)
               AND (CAST(:force AS INTEGER) = 1 OR (mail_retryable = 1 AND mail_attempts < :max_attempts
                    AND (mail_next_attempt_at IS NULL OR mail_next_attempt_at <= :now)))
             RETURNING *"
        );
        $statement->execute([
            'now' => Clock::nowIso(),
            'attempted_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'),
            'force' => $forceRetry ? 1 : 0,
            'id' => $submissionId,
            'expected_status' => $expectedStatus,
            'stale_cutoff' => Clock::relativeIso(-900),
            'max_attempts' => max(1, $maxAttempts),
        ]);
        $row = $statement->fetch();
        $statement->closeCursor();

        return $row === false ? null : $row;
    }

    public function findDueMail(int $limit = 100, bool $includeFailed = true, int $maxAttempts = 5): array
    {
        // A worker may die after consuming its final attempt. Do not leave that
        // row pending forever or resend it beyond the persisted retry budget.
        $reap = $this->pdo->prepare(
            "UPDATE submissions SET status = 'failed', mail_retryable = 0,
                mail_next_attempt_at = NULL, locked_at = NULL,
                error_message = COALESCE(error_message, 'Mail retry limit reached; the last worker may have stopped during delivery.')
             WHERE status IN ('pending_mail', 'failed') AND mail_attempts >= :max_attempts
               AND mail_retryable = 1 AND (locked_at IS NULL OR locked_at < :stale_cutoff)"
        );
        $reap->execute(['max_attempts' => max(1, $maxAttempts), 'stale_cutoff' => Clock::relativeIso(-900)]);
        $statement = $this->pdo->prepare(
            "SELECT * FROM submissions
             WHERE (status = 'pending_mail' OR (CAST(:include_failed AS INTEGER) = 1 AND status = 'failed'))
               AND mail_retryable = 1 AND mail_attempts < :max_attempts
               AND (mail_next_attempt_at IS NULL OR mail_next_attempt_at <= :now)
               AND (locked_at IS NULL OR locked_at < :stale_cutoff)
             ORDER BY CASE WHEN status = 'pending_mail' THEN 0 ELSE 1 END ASC,
                 mail_attempted_at ASC, created_at ASC, id ASC LIMIT :limit"
        );
        $statement->bindValue(':include_failed', $includeFailed ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(':max_attempts', max(1, $maxAttempts), PDO::PARAM_INT);
        $statement->bindValue(':now', Clock::nowIso(), PDO::PARAM_STR);
        $statement->bindValue(':stale_cutoff', Clock::relativeIso(-900), PDO::PARAM_STR);
        $statement->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function markReviewed(int $submissionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE submissions
             SET reviewed_at = :reviewed_at
             WHERE id = :id'
        );

        $statement->execute([
            'reviewed_at' => Clock::nowIso(),
            'id' => $submissionId,
        ]);
    }

    public function markReviewedMany(array $submissionIds): void
    {
        $ids = $this->validIds($submissionIds);
        if ($ids === []) {
            return;
        }
        $statement = $this->pdo->prepare('UPDATE submissions SET reviewed_at = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $statement->execute(array_merge([Clock::nowIso()], $ids));
    }

    public function delete(int $submissionId): void
    {
        $submission = $this->find($submissionId);
        $statement = $this->pdo->prepare('DELETE FROM submissions WHERE id = :id');
        $statement->execute(['id' => $submissionId]);

        if ($statement->rowCount() > 0 && $submission !== null) {
            $this->deletePayloadUploads((string) $submission['payload']);
        }
    }

    public function deleteMany(array $submissionIds): void
    {
        $ids = $this->validIds($submissionIds);
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $select = $this->pdo->prepare('SELECT payload FROM submissions WHERE id IN (' . $placeholders . ')');
        $select->execute($ids);
        $payloads = $select->fetchAll(PDO::FETCH_COLUMN);
        $delete = $this->pdo->prepare('DELETE FROM submissions WHERE id IN (' . $placeholders . ')');
        $delete->execute($ids);
        foreach ($payloads as $payload) {
            $this->deletePayloadUploads((string) $payload);
        }
    }

    public function deleteOlderThan(int $days): int
    {
        $cutoff = Clock::relativeIso(-(max(1, $days) * 86400));
        $deleted = 0;

        // Retention can process years of submissions; retain only one small batch
        // of payloads in memory while removing their corresponding uploads.
        do {
            $select = $this->pdo->prepare(
                'SELECT id, payload FROM submissions WHERE created_at < :cutoff ORDER BY id LIMIT 100'
            );
            $select->execute(['cutoff' => $cutoff]);
            $rows = $select->fetchAll();

            foreach ($rows as $row) {
                $this->delete((int) $row['id']);
                $deleted++;
            }
        } while ($rows !== []);

        return $deleted;
    }

    public function find(int $submissionId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM submissions WHERE id = :id');
        $statement->execute(['id' => $submissionId]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    public function findPaginated(
        ?string $formId,
        ?string $status,
        int $page,
        int $perPage,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $tag = null
    ): array
    {
        [$where, $params] = $this->buildFilter($formId, $status, $search, $dateFrom, $dateTo, $tag);

        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $offset = ($page - 1) * $perPage;

        $statement = $this->pdo->prepare(
            'SELECT * FROM submissions' . $where . '
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );

        foreach ($params as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }

        $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function findForExport(
        ?string $formId,
        ?string $status,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $tag = null
    ): array
    {
        [$where, $params] = $this->buildFilter($formId, $status, $search, $dateFrom, $dateTo, $tag);

        $statement = $this->pdo->prepare(
            'SELECT * FROM submissions' . $where . '
             ORDER BY created_at DESC, id DESC'
        );
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function iterateForExport(?string $formId, ?string $status, ?string $search = null, ?string $dateFrom = null, ?string $dateTo = null, ?string $tag = null): iterable
    {
        [$where, $params] = $this->buildFilter($formId, $status, $search, $dateFrom, $dateTo, $tag);
        $statement = $this->pdo->prepare('SELECT * FROM submissions' . $where . ' ORDER BY created_at DESC, id DESC');
        $statement->execute($params);

        while (($row = $statement->fetch()) !== false) {
            yield $row;
        }
    }

    public function setApproval(int $submissionId, string $approval): void
    {
        if (!in_array($approval, ['pending', 'approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('Invalid publication approval.');
        }
        $statement = $this->pdo->prepare('UPDATE submissions SET publication_approval = :approval WHERE id = :id');
        $statement->execute(['approval' => $approval, 'id' => $submissionId]);
    }

    public function iterateApproved(string $formId): iterable
    {
        return $this->iteratePublic($formId, ExportConfig::normalize(null));
    }

    public function iteratePublic(string $formId, array $config): iterable
    {
        $config = ExportConfig::normalize($config);
        $where = "form_id = :form_id AND status NOT LIKE 'blocked_%'";
        $parameters = ['form_id' => $formId];
        if ($config['approval'] === 'approved') {
            $where .= " AND publication_approval = 'approved'";
        }
        if ($config['date_from'] !== '') {
            $where .= ' AND created_at >= :date_from';
            $parameters['date_from'] = $config['date_from'] . 'T00:00:00+00:00';
        }
        if ($config['date_to'] !== '') {
            $where .= ' AND created_at <= :date_to';
            $parameters['date_to'] = $config['date_to'] . 'T23:59:59+00:00';
        }
        $order = 'id';
        if ($config['sort_by'] !== 'id') {
            $order = 'json_extract(payload, :sort_path)';
            $parameters['sort_path'] = '$."' . $config['sort_by'] . '"';
        }
        $direction = $config['sort_direction'] === 'desc' ? 'DESC' : 'ASC';
        $statement = $this->pdo->prepare('SELECT id, payload FROM submissions WHERE ' . $where . ' ORDER BY ' . $order . ' ' . $direction . ', id ' . $direction);
        $statement->execute($parameters);
        while (($row = $statement->fetch()) !== false) {
            yield $row;
        }
    }

    public function exportChanges(string $formId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM form_export_changes WHERE form_id = :form_id');
        $statement->execute(['form_id' => $formId]);
        $row = $statement->fetch() ?: [];
        unset($row['form_id']);
        return array_map('intval', $row);
    }

    public function queueExport(string $formId): void
    {
        $statement = $this->pdo->prepare("INSERT INTO form_export_changes (form_id, revision, webhook_revision, changed_at)
            VALUES (:form_id, 1, 1, unixepoch())
            ON CONFLICT(form_id) DO UPDATE SET revision = revision + 1, webhook_revision = revision + 1, changed_at = unixepoch()");
        $statement->execute(['form_id' => $formId]);
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            'SELECT * FROM submissions WHERE id IN (' . $placeholders . ')
             ORDER BY created_at DESC, id DESC'
        );
        $statement->execute($ids);

        return $statement->fetchAll();
    }

    public function findFailed(int $limit = 100): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM submissions
             WHERE status = :status
             ORDER BY mail_attempted_at ASC, created_at ASC, id ASC
             LIMIT :limit'
        );
        $statement->bindValue(':status', 'failed', PDO::PARAM_STR);
        $statement->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function findPendingMail(int $limit = 100, bool $includeFailed = false): array
    {
        $statuses = $includeFailed ? ['pending_mail', 'failed'] : ['pending_mail'];
        $placeholders = implode(', ', array_fill(0, count($statuses), '?'));
        $statement = $this->pdo->prepare(
            'SELECT * FROM submissions
             WHERE status IN (' . $placeholders . ')
             ORDER BY CASE WHEN status = \'pending_mail\' THEN 0 ELSE 1 END ASC, mail_attempted_at ASC, created_at ASC, id ASC
             LIMIT ?'
        );
        $statement->execute([...$statuses, max(1, $limit)]);

        return $statement->fetchAll();
    }

    public function deliveryLog(int $limit = 100, int $offset = 0): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, form_id, status, error_message, created_at, sent_at, reviewed_at,
                 mail_attempts, mail_next_attempt_at, mail_retryable
             FROM submissions
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $statement->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function deliveryLogCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM submissions WHERE status IN ("pending_mail", "sent", "failed")')->fetchColumn();
    }

    public function analytics(): array
    {
        $statement = $this->pdo->prepare(
            <<<SQL
            SELECT
                form_id,
                COUNT(*) AS total,
                SUM(CASE WHEN created_at >= :day_cutoff THEN 1 ELSE 0 END) AS day_count,
                SUM(CASE WHEN created_at >= :week_cutoff THEN 1 ELSE 0 END) AS week_count,
                SUM(CASE WHEN created_at >= :month_cutoff THEN 1 ELSE 0 END) AS month_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
                SUM(CASE WHEN status LIKE 'blocked_%' THEN 1 ELSE 0 END) AS blocked_count,
                MAX(created_at) AS last_submission
            FROM submissions
            GROUP BY form_id
            ORDER BY total DESC, form_id ASC
            SQL
        );
        $statement->execute([
            'day_cutoff' => Clock::relativeIso(-86400),
            'week_cutoff' => Clock::relativeIso(-(7 * 86400)),
            'month_cutoff' => Clock::relativeIso(-(30 * 86400)),
        ]);

        return $statement->fetchAll();
    }

    public function analyticsOverview(int $days = 30, ?string $formId = null): array
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $cutoff = Clock::relativeIso(-(($days - 1) * 86400));
        $where = ' WHERE created_at >= :cutoff';
        $params = ['cutoff' => substr($cutoff, 0, 10) . 'T00:00:00+00:00'];

        if ($formId !== null && $formId !== '') {
            $where .= ' AND form_id = :form_id';
            $params['form_id'] = $formId;
        }

        // Only accepted submissions identify people; missing emails are not identities.
        $peopleSql = "COUNT(DISTINCT CASE WHEN status NOT LIKE 'blocked_%'
            AND json_type(payload, '$.email') = 'text'
            THEN NULLIF(lower(trim(json_extract(payload, '$.email'))), '') END)";
        $acceptedSql = "SUM(CASE WHEN status NOT LIKE 'blocked_%' THEN 1 ELSE 0 END)";
        $summaryStatement = $this->pdo->prepare(
            'SELECT COUNT(*) AS total, ' . $peopleSql . ' AS unique_emails, ' . $acceptedSql . ' AS accepted,
                    SUM(CASE WHEN status = "sent" THEN 1 ELSE 0 END) AS sent,
                    SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN status LIKE "blocked_%" THEN 1 ELSE 0 END) AS blocked
             FROM submissions' . $where
        );
        $summaryStatement->execute($params);
        $summaryRow = $summaryStatement->fetch() ?: [];
        $total = (int) ($summaryRow['total'] ?? 0);
        $sent = (int) ($summaryRow['sent'] ?? 0);
        $blocked = (int) ($summaryRow['blocked'] ?? 0);
        $deliverable = max(0, $total - $blocked);

        $trendStatement = $this->pdo->prepare(
            'SELECT substr(created_at, 1, 10) AS date, COUNT(*) AS total
             FROM submissions' . $where . '
             GROUP BY substr(created_at, 1, 10)
             ORDER BY date ASC'
        );
        $trendStatement->execute($params);
        $trendByDate = [];

        foreach ($trendStatement->fetchAll() as $row) {
            $trendByDate[(string) $row['date']] = (int) $row['total'];
        }

        $trend = [];
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $date = substr(Clock::relativeIso(-($offset * 86400)), 0, 10);
            $trend[] = ['date' => $date, 'total' => $trendByDate[$date] ?? 0];
        }

        $statusStatement = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS total FROM submissions' . $where . '
             GROUP BY status ORDER BY total DESC, status ASC'
        );
        $statusStatement->execute($params);
        $statuses = array_map(
            static fn (array $row): array => ['status' => (string) $row['status'], 'total' => (int) $row['total']],
            $statusStatement->fetchAll()
        );

        $formStatement = $this->pdo->prepare(
            'SELECT form_id, COUNT(*) AS total, ' . $peopleSql . ' AS unique_emails, '
                . $acceptedSql . ' AS accepted,
                SUM(CASE WHEN status = "sent" THEN 1 ELSE 0 END) AS sent
                FROM submissions' . $where . '
             GROUP BY form_id ORDER BY total DESC, form_id ASC'
        );
        $formStatement->execute($params);
        $forms = array_map(
            static fn (array $row): array => ['form_id' => (string) $row['form_id'], 'total' => (int) $row['total'], 'accepted' => (int) $row['accepted'], 'unique_emails' => (int) $row['unique_emails'], 'sent' => (int) $row['sent']],
            $formStatement->fetchAll()
        );

        return [
            'summary' => [
                'total' => $total,
                'unique_emails' => (int) ($summaryRow['unique_emails'] ?? 0),
                'accepted' => $deliverable,
                'sent' => $sent,
                'failed' => (int) ($summaryRow['failed'] ?? 0),
                'blocked' => $blocked,
                'delivery_rate' => $deliverable > 0 ? round(($sent / $deliverable) * 100, 1) : 0.0,
            ],
            'trend' => $trend,
            'statuses' => $statuses,
            'forms' => $forms,
        ];
    }

    public function count(
        ?string $formId,
        ?string $status,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $tag = null
    ): int {
        [$where, $params] = $this->buildFilter($formId, $status, $search, $dateFrom, $dateTo, $tag);

        $statement = $this->pdo->prepare('SELECT COUNT(*) AS total FROM submissions' . $where);
        $statement->execute($params);

        return (int) $statement->fetch()['total'];
    }

    public function oldestCreatedAtByStatus(string $status): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT created_at FROM submissions
             WHERE status = :status
             ORDER BY created_at ASC, id ASC
             LIMIT 1'
        );
        $statement->execute(['status' => $status]);
        $row = $statement->fetch();

        return $row === false ? null : (string) $row['created_at'];
    }

    private function deletePayloadUploads(string $payloadJson): void
    {
        if ($this->uploadDirectory === '') {
            return;
        }

        $payload = json_decode($payloadJson, true);

        if (!is_array($payload)) {
            return;
        }

        UploadFileCleaner::deletePayloadUploads($payload, $this->uploadDirectory);
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function buildFilter(
        ?string $formId,
        ?string $status,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $tag = null
    ): array
    {
        $conditions = [];
        $params = [];

        if ($formId !== null) {
            $conditions[] = 'form_id = :form_id';
            $params['form_id'] = $formId;
        }

        if ($status !== null) {
            $conditions[] = 'status = :status';
            $params['status'] = $status;
        }

        if ($search !== null && trim($search) !== '') {
            $conditions[] = 'id IN (SELECT rowid FROM submissions_search WHERE x LIKE :search ESCAPE \'\\\')';
            $params['search'] = '%' . addcslashes(trim($search), '\\%_') . '%';
        }

        if ($tag !== null && $tag !== '') {
            // The trigram index narrows candidates; json_each makes the match exact so
            // "urgent" never matches "urgent-later" or a note that merely mentions it.
            $conditions[] = 'id IN (SELECT rowid FROM submissions_search WHERE x LIKE :tag_like ESCAPE \'\\\')'
                . ' AND EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(internal_tags) THEN internal_tags ELSE \'[]\' END) WHERE value = :tag)';
            $params['tag_like'] = '%' . addcslashes(json_encode($tag, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), '\\%_') . '%';
            $params['tag'] = $tag;
        }

        if ($dateFrom !== null && trim($dateFrom) !== '') {
            $conditions[] = 'created_at >= :date_from';
            $params['date_from'] = trim($dateFrom) . 'T00:00:00+00:00';
        }

        if ($dateTo !== null && trim($dateTo) !== '') {
            $conditions[] = 'created_at <= :date_to';
            $params['date_to'] = trim($dateTo) . 'T23:59:59+00:00';
        }

        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

        return [$where, $params];
    }

    private function createSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS submissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                form_id TEXT NOT NULL,
                payload TEXT NOT NULL,
                ip_hash TEXT,
                status TEXT NOT NULL DEFAULT "received",
                error_message TEXT,
                created_at TEXT NOT NULL,
                sent_at TEXT,
                reviewed_at TEXT
            )'
        );

        $this->upgradeSubmissionColumns();

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submissions_form_id ON submissions(form_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submissions_publication ON submissions(form_id, publication_approval, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submissions_status ON submissions(status)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submissions_created_at ON submissions(created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submissions_form_status_created_at ON submissions(form_id, status, created_at)');

        $this->createSearchIndex();
        $this->createExportChangeTracking();
        $this->createHistoryTable();
    }

    private function createHistoryTable(): void
    {
        // IF NOT EXISTS keeps concurrent first requests safe; the cascade removes the
        // history together with its submission (retention, GDPR deletion).
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS submission_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            submission_id INTEGER NOT NULL REFERENCES submissions(id) ON DELETE CASCADE,
            actor TEXT NOT NULL,
            event TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_submission_history_submission ON submission_history(submission_id, id)');
    }

    private function createExportChangeTracking(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS form_export_changes (
            form_id TEXT PRIMARY KEY, revision INTEGER NOT NULL DEFAULT 0,
            create_revision INTEGER NOT NULL DEFAULT 0, approval_revision INTEGER NOT NULL DEFAULT 0,
            update_revision INTEGER NOT NULL DEFAULT 0, delete_revision INTEGER NOT NULL DEFAULT 0,
            webhook_revision INTEGER NOT NULL DEFAULT 0, changed_at INTEGER NOT NULL DEFAULT 0
        )');
        foreach ([
            'create' => ['AFTER INSERT', 'new', ''],
            'approval' => ['AFTER UPDATE OF publication_approval', 'new', 'WHEN new.publication_approval IS NOT old.publication_approval'],
            'update' => ['AFTER UPDATE OF payload', 'new', 'WHEN new.payload IS NOT old.payload'],
            'delete' => ['AFTER DELETE', 'old', ''],
        ] as $event => [$operation, $row, $condition]) {
            $this->pdo->exec("CREATE TRIGGER IF NOT EXISTS form_export_$event $operation ON submissions $condition BEGIN
                INSERT INTO form_export_changes (form_id, revision, {$event}_revision, changed_at)
                VALUES ($row.form_id, 1, 1, unixepoch())
                ON CONFLICT(form_id) DO UPDATE SET revision = revision + 1, {$event}_revision = revision + 1, changed_at = unixepoch();
            END");
        }
    }

    private function upgradeSubmissionColumns(): void
    {
        $required = [
            'publication_approval' => "TEXT NOT NULL DEFAULT 'pending'",
            'delivery_recipient' => 'TEXT',
            'internal_notes' => 'TEXT',
            'internal_tags' => 'TEXT',
            'geo_country' => 'TEXT',
            'geo_city' => 'TEXT',
            'reviewed_at' => 'TEXT',
            'locked_at' => 'TEXT',
            'mail_attempted_at' => 'TEXT',
            'mail_attempts' => 'INTEGER NOT NULL DEFAULT 0',
            'mail_next_attempt_at' => 'TEXT',
            'mail_retryable' => 'INTEGER NOT NULL DEFAULT 1',
        ];
        $columns = $this->pdo->query('PRAGMA table_info(submissions)')->fetchAll();

        if (array_diff(array_keys($required), array_column($columns, 'name')) === []) {
            return;
        }

        // Only an actual upgrade takes a writer lock. Recheck after acquiring
        // it because another startup may have already completed the migration.
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            $columns = $this->pdo->query('PRAGMA table_info(submissions)')->fetchAll();
            $existing = array_column($columns, 'name');

            foreach (array_diff(array_keys($required), $existing) as $column) {
                $this->pdo->exec('ALTER TABLE submissions ADD COLUMN ' . $column . ' ' . $required[$column]);
            }

            if (!in_array('mail_attempts', $existing, true)) {
                $this->pdo->exec("UPDATE submissions SET mail_attempts = 1 WHERE status IN ('sent', 'failed')");
            }
            if (!in_array('mail_retryable', $existing, true)) {
                $this->pdo->exec("UPDATE submissions SET mail_retryable = 0 WHERE status = 'sent'");
            }

            $this->pdo->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->pdo->exec('ROLLBACK');
            throw $exception;
        }
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function validIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /**
     * A trigram-tokenized FTS5 table so free-text search can use an index instead of scanning
     * every row with LIKE '%term%'. Kept in sync via triggers so no repository method needs to
     * know about it; `x` holds the concatenated searchable columns (including internal notes
     * and tags) for one submission.
     */
    private function createSearchIndex(): void
    {
        if (!$this->searchIndexIsCurrent()) {
            // Multiple workers may initialize a legacy database together. Only one may
            // (re)build the index and its triggers; recheck under the write lock. Triggers and
            // contents change in one transaction, so writers never see a half-migrated index.
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                if (!$this->searchIndexIsCurrent()) {
                    foreach (['ai', 'au', 'ad'] as $suffix) {
                        $this->pdo->exec('DROP TRIGGER IF EXISTS submissions_search_' . $suffix);
                    }
                    $this->pdo->exec('DROP TABLE IF EXISTS submissions_search');
                    $this->pdo->exec("CREATE VIRTUAL TABLE submissions_search USING fts5(x, tokenize = 'trigram')");
                    $this->pdo->exec('INSERT INTO submissions_search (rowid, x) SELECT id, ' . self::searchDocument('') . ' FROM submissions');
                    $this->createSearchTriggers();
                }
                $this->pdo->exec('COMMIT');
            } catch (\Throwable $exception) {
                $this->pdo->exec('ROLLBACK');
                throw $exception;
            }
        }
    }

    /**
     * Current means: table present and all three triggers index notes and tags.
     *
     * @phpstan-impure Reads database state that other processes change.
     */
    private function searchIndexIsCurrent(): bool
    {
        $table = (bool) $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'submissions_search'")->fetchColumn();
        if (!$table) {
            return false;
        }
        $triggers = $this->pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name IN ('submissions_search_ai', 'submissions_search_au', 'submissions_search_ad')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($triggers) !== 3) {
            return false;
        }
        foreach (['submissions_search_ai', 'submissions_search_au'] as $name) {
            if (!str_contains((string) $triggers[$name], 'internal_notes') || !str_contains((string) $triggers[$name], 'internal_tags')) {
                return false;
            }
        }
        return true;
    }

    /** SQL expression for the searchable text of one row; $row is '' or 'new.'. */
    private static function searchDocument(string $row): string
    {
        return "{$row}form_id || ' ' || {$row}status || ' ' || COALESCE({$row}error_message, '') || ' ' || {$row}payload"
            . " || ' ' || COALESCE({$row}internal_notes, '') || ' ' || COALESCE({$row}internal_tags, '')";
    }

    private function createSearchTriggers(): void
    {
        $document = self::searchDocument('new.');
        $this->pdo->exec(
            "CREATE TRIGGER submissions_search_ai AFTER INSERT ON submissions BEGIN
                INSERT INTO submissions_search (rowid, x) VALUES (new.id, {$document});
            END"
        );

        $this->pdo->exec(
            "CREATE TRIGGER submissions_search_au AFTER UPDATE ON submissions BEGIN
                DELETE FROM submissions_search WHERE rowid = old.id;
                INSERT INTO submissions_search (rowid, x) VALUES (new.id, {$document});
            END"
        );

        $this->pdo->exec(
            'CREATE TRIGGER submissions_search_ad AFTER DELETE ON submissions BEGIN
                DELETE FROM submissions_search WHERE rowid = old.id;
            END'
        );
    }
}
