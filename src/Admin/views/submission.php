<?php
/** @var array<string, mixed> $submission */
/** @var string|null $error */
/** @var list<array{actor: string, event: string, detail: string, created_at: string}> $history */
$history = get_defined_vars()['history'] ?? [];
$payload = json_decode((string) $submission['payload'], true) ?? [];
$displayPayload = \formflow\SubmissionPayloadFormatter::displayFields(is_array($payload) ? $payload : []);
$uploads = [];

if (is_array($payload)) {
    foreach ($payload as $field => $value) {
        if (is_array($value) && ($value['type'] ?? null) === 'upload') {
            $uploads[(string) $field] = $value;
        }
    }
}

$submissionStatus = (string) $submission['status'];
$statusClass = 'status-' . preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($submissionStatus));
?>
<div class="page-header">
    <div>
        <p class="page-kicker">Submission detail</p>
        <h1>Submission #<?= (int) $submission['id'] ?></h1>
        <p class="page-meta"><?= htmlspecialchars((string) $submission['form_id'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <div class="header-actions">
        <a href="/admin" class="button secondary">Back to list</a>
    </div>
</div>

<?php if (($error ?? null) !== null): ?>
    <p class="banner error"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

<div class="panel">
    <div class="section-heading">
        <h2>Actions</h2>
    </div>
    <div class="form-actions">
        <form method="POST" action="/admin/submissions/<?= (int) $submission['id'] ?>/action" class="inline">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="review">
            <button type="submit" class="secondary">Mark reviewed</button>
        </form>
        <form method="POST" action="/admin/submissions/<?= (int) $submission['id'] ?>/action" class="inline">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="resend">
            <button type="submit" class="secondary">Resend email</button>
        </form>
        <form method="POST" action="/admin/submissions/<?= (int) $submission['id'] ?>/action" class="inline">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="delete">
            <button type="submit" class="danger-button" data-confirm="Delete this submission? This cannot be undone.">Delete</button>
        </form>
    </div>
</div>

<section class="panel">
    <h2>Publication approval</h2>
    <p class="muted">Only approved submissions can appear in public exports. Reviewing a submission does not approve it.</p>
    <p class="banner">Deleting or rejecting a published submission removes it from future exports. Copies may remain in Git history, backups and previous deployments.</p>
    <form method="POST" action="/admin/submissions/<?= (int) $submission['id'] ?>/action">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="publication_approval">
        <label><span>Public export status</span><select name="approval">
            <?php foreach (['pending', 'approved', 'rejected'] as $approval): ?>
                <option value="<?= $approval ?>"<?= ($submission['publication_approval'] ?? 'pending') === $approval ? ' selected' : '' ?>><?= ucfirst($approval) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit">Save publication approval</button>
    </form>
</section>

<section class="panel">
    <div class="section-heading"><h2 id="internal-notes-heading">Internal notes and tags</h2></div>
    <p class="muted">Visible only to administrators and not included in outgoing notifications.</p>
    <?php $internalTags = json_decode((string) ($submission['internal_tags'] ?? '[]'), true); ?>
    <form method="POST" action="/admin/submissions/<?= (int) $submission['id'] ?>/action" aria-labelledby="internal-notes-heading">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="internal_notes">
        <label><span>Tags (comma-separated, up to 10)</span><input name="internal_tags" type="text" value="<?= htmlspecialchars(is_array($internalTags) ? implode(', ', array_filter($internalTags, 'is_string')) : '', ENT_QUOTES, 'UTF-8') ?>"></label>
        <label><span>Internal notes</span><textarea name="internal_notes" rows="4" maxlength="5000"><?= htmlspecialchars((string) ($submission['internal_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea></label>
        <div class="form-actions"><button type="submit">Save notes and tags</button></div>
    </form>
</section>

<?php if ($history !== []): ?>
<section class="panel">
    <div class="section-heading"><h2>History</h2></div>
    <div class="table-wrap embedded">
        <table>
            <thead><tr><th>When</th><th>Who</th><th>Change</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach ($history as $entry): ?>
                <tr>
                    <td><time datetime="<?= htmlspecialchars($entry['created_at'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($entry['created_at'], ENT_QUOTES, 'UTF-8') ?></time></td>
                    <td><?= htmlspecialchars($entry['actor'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($entry['event'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($entry['detail'], ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<div class="table-wrap">
    <table class="key-value">
        <tbody>
            <tr><th>Form</th><td><?= htmlspecialchars((string) $submission['form_id'], ENT_QUOTES, 'UTF-8') ?></td></tr>
            <tr><th>Status</th><td><span class="status-pill <?= htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($submissionStatus, ENT_QUOTES, 'UTF-8') ?></span></td></tr>
            <?php if (array_key_exists('mail_attempts', $submission)): ?>
                <tr><th>Email attempts</th><td><?= (int) $submission['mail_attempts'] ?></td></tr>
                <tr><th>Email retry</th><td>
                    <?php if ($submissionStatus === 'sent'): ?>Delivered
                    <?php elseif (!empty($submission['mail_next_attempt_at'])): ?>Next retry: <?= htmlspecialchars((string) $submission['mail_next_attempt_at'], ENT_QUOTES, 'UTF-8') ?>
                    <?php elseif ($submissionStatus === 'failed' && empty($submission['mail_retryable'])): ?>Stopped — manual resend available
                    <?php elseif (in_array($submissionStatus, ['pending_mail', 'failed'], true)): ?>Waiting for worker
                    <?php else: ?>Not scheduled<?php endif; ?>
                </td></tr>
            <?php endif; ?>
            <tr><th>Created</th><td><time datetime="<?= htmlspecialchars((string) $submission['created_at'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $submission['created_at'], ENT_QUOTES, 'UTF-8') ?></time></td></tr>
            <tr><th>Approximate location</th><td><?php
                $location = array_filter([(string) ($submission['geo_city'] ?? ''), (string) ($submission['geo_country'] ?? '')], static fn (string $part): bool => $part !== '');
                echo $location !== [] ? htmlspecialchars(implode(', ', $location), ENT_QUOTES, 'UTF-8') : '<span class="muted">Unavailable</span>';
            ?></td></tr>
            <tr><th>Sent</th><td><?= !empty($submission['sent_at']) ? htmlspecialchars((string) $submission['sent_at'], ENT_QUOTES, 'UTF-8') : '<span class="muted">Not sent</span>' ?></td></tr>
            <tr><th>Reviewed</th><td><?= !empty($submission['reviewed_at']) ? htmlspecialchars((string) $submission['reviewed_at'], ENT_QUOTES, 'UTF-8') : '<span class="muted">Not reviewed</span>' ?></td></tr>
            <tr><th>Error</th><td><?= !empty($submission['error_message']) ? htmlspecialchars((string) $submission['error_message'], ENT_QUOTES, 'UTF-8') : '<span class="muted">None</span>' ?></td></tr>
        </tbody>
    </table>
</div>

<?php if ($uploads !== []): ?>
    <div class="section-heading">
        <h2>Uploads</h2>
    </div>
    <div class="table-wrap">
        <table class="key-value">
            <tbody>
                <?php foreach ($uploads as $field => $upload): ?>
                    <tr>
                        <th><?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?></th>
                        <td>
                            <a class="button secondary" href="/admin/submissions/<?= (int) $submission['id'] ?>/uploads/<?= rawurlencode($field) ?>">
                                Download <?= htmlspecialchars((string) ($upload['original_name'] ?? 'upload'), ENT_QUOTES, 'UTF-8') ?>
                            </a>
                            <?php if (isset($upload['size_bytes'])): ?>
                                <span class="muted"><?= htmlspecialchars(\formflow\SubmissionPayloadFormatter::displayValue($upload), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<div class="section-heading">
    <h2>Payload</h2>
</div>
<div class="table-wrap">
    <table class="key-value">
        <tbody>
            <?php foreach ($displayPayload as $field => $value): ?>
                <tr>
                    <th><?= htmlspecialchars((string) $field, ENT_QUOTES, 'UTF-8') ?></th>
                    <td><?= nl2br(htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($displayPayload === []): ?>
                <tr><td colspan="2" class="empty-state">No payload fields were stored for this submission.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
