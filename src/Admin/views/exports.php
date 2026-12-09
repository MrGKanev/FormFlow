<?php
/** @var string $formId */
/** @var array<string, mixed> $config */
/** @var array<string, mixed> $state */
/** @var string $csrfToken */
/** @var string|null $error */
/** @var string|null $message */
/** @var string|null $preview */
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header">
    <div><p class="page-kicker"><?= $escape($formId) ?></p><h1>Export &amp; Synchronization</h1></div>
    <a class="button secondary" href="/admin/forms/<?= rawurlencode($formId) ?>/edit">Back to form</a>
</div>
<?php if ($error !== null): ?><p class="banner error"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($message !== null): ?><p class="banner"><?= $escape($message) ?></p><?php endif; ?>
<p class="banner">Exports publish only explicitly selected fields from approved submissions. Select public data carefully. Deleted information can remain in Git history, backups and previous deployments; removing a record here does not erase those copies.</p>
<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
    <input type="hidden" name="action" value="save">
    <div class="form-grid">
        <label class="checkbox-label"><input type="checkbox" name="export[enabled]" value="1"<?= $config['enabled'] ? ' checked' : '' ?>><span>Enable scheduled exports</span></label>
        <label><span>Format</span><input value="JSON — approved submissions only" readonly></label>
        <label class="span-2"><span>Public payload fields (one per line or comma-separated)</span><textarea name="export[fields]" rows="5"><?= $escape(implode("\n", $config['fields'])) ?></textarea></label>
        <label><span>Output filename (relative to this form's export directory)</span><input name="export[filename]" value="<?= $escape($config['filename']) ?>" required></label>
        <label><span>Interval in minutes (5–10080)</span><input type="number" min="5" max="10080" name="export[interval_minutes]" value="<?= (int) $config['interval_minutes'] ?>" required></label>
        <label class="span-2"><span>Git repository URL (optional, HTTPS or SSH, without credentials)</span><input name="export[repository]" value="<?= $escape($config['repository']) ?>"></label>
        <label><span>Existing target branch</span><input name="export[branch]" value="<?= $escape($config['branch']) ?>" required></label>
        <label><span>Target directory in repository</span><input name="export[target_directory]" value="<?= $escape($config['target_directory']) ?>"></label>
        <label><span>HTTPS Git username (provider account or oauth2)</span><input name="export[username]" value="<?= $escape($config['username']) ?>" required></label>
        <label><span>Token environment variable (optional)</span><input name="export[token_env]" value="<?= $escape($config['token_env']) ?>" placeholder="FORMFLOW_GIT_TOKEN_DIRECTORY"></label>
        <label><span>Commit message ({form_id}, {count}, {date})</span><input name="export[commit_message]" value="<?= $escape($config['commit_message']) ?>"></label>
    </div>
    <p class="muted">SSH uses server-managed keys and known_hosts. Tokens must be configured on the server. Save settings before using the actions below. The worker groups changes within the selected interval.</p>
    <button type="submit">Save export settings</button>
</form>
<div class="panel">
    <h2>Manual actions</h2>
    <form method="POST" class="form-actions">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <button type="submit" name="action" value="preview" class="secondary">Preview (up to 20 records)</button>
        <button type="submit" name="action" value="test" class="secondary">Test connection</button>
        <button type="submit" name="action" value="export">Export Now</button>
        <button type="submit" name="action" value="sync">Sync Now</button>
    </form>
    <?php if ($preview !== null): ?><pre><?= $escape($preview) ?></pre><?php endif; ?>
</div>
<div class="panel">
    <h2>Synchronization status</h2>
    <dl>
        <dt>Output path</dt><dd><?= $escape($state['output'] ?? 'No export yet') ?></dd>
        <dt>Last successful export</dt><dd><?= $escape($state['last_export'] ?? 'Never') ?></dd>
        <dt>Last successful synchronization</dt><dd><?= $escape($state['last_sync'] ?? 'Never') ?></dd>
        <dt>Next scheduled attempt</dt><dd><?= $config['enabled'] && isset($state['next_run']) ? $escape(gmdate('c', (int) $state['next_run'])) : ($config['enabled'] ? 'Next worker run' : 'Disabled') ?></dd>
        <dt>Records / file size</dt><dd><?= (int) ($state['record_count'] ?? 0) ?> records / <?= (int) ($state['file_size'] ?? 0) ?> bytes</dd>
        <dt>Consecutive failures</dt><dd><?= (int) ($state['failures'] ?? 0) ?></dd>
        <dt>Last error</dt><dd><?= $escape($state['error'] ?? 'None') ?></dd>
    </dl>
    <h3>Recent operations</h3>
    <ul><?php foreach (array_reverse($state['history'] ?? []) as $entry): ?><li><?= $escape($entry['at']) ?> — <?= $escape($entry['result']) ?> <?= $escape($entry['error'] ?? '') ?></li><?php endforeach; ?></ul>
</div>
