<?php
/** @var string $formId */
/** @var array<string, mixed> $config */
/** @var array<string, mixed> $state */
/** @var string $csrfToken */
/** @var list<array<string, mixed>> $versions */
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
<p class="banner">Exports publish only explicitly selected fields. Approved submissions are required by default; choosing all submissions also includes pending and rejected records. Select public data carefully. Deleted information can remain in Git history, retained versions, backups and previous deployments; removing a record here does not erase those copies.</p>
<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="export[options_controlled]" value="1">
    <div class="form-grid">
        <label class="checkbox-label"><input type="checkbox" name="export[enabled]" value="1"<?= $config['enabled'] ? ' checked' : '' ?>><span>Enable scheduled exports</span></label>
        <label><span>Format</span><select name="export[format]">
            <?php foreach (['json', 'csv', 'xml', 'jsonl'] as $format): ?><option value="<?= $format ?>"<?= $config['format'] === $format ? ' selected' : '' ?>><?= strtoupper($format) ?></option><?php endforeach; ?>
        </select></label>
        <label><span>Export mode</span><select name="export[mode]">
            <option value="full"<?= $config['mode'] === 'full' ? ' selected' : '' ?>>Full snapshot</option>
            <option value="incremental"<?= $config['mode'] === 'incremental' ? ' selected' : '' ?>>Incremental (changes + recovery snapshot)</option>
        </select></label>
        <label><span>Publication approval</span><select name="export[approval]">
            <option value="approved"<?= $config['approval'] === 'approved' ? ' selected' : '' ?>>Approved only</option>
            <option value="all"<?= $config['approval'] === 'all' ? ' selected' : '' ?>>All submissions (including pending and rejected, excluding blocked spam)</option>
        </select></label>
        <label class="span-2"><span>Public payload fields (one per line or comma-separated)</span><textarea name="export[fields]" rows="5"><?= $escape(implode("\n", $config['fields'])) ?></textarea></label>
        <label><span>Output filename (relative to this form's export directory)</span><input name="export[filename]" value="<?= $escape($config['filename']) ?>" required></label>
        <label class="span-2"><span>Field mapping: source | output name (selected public fields only)</span><textarea name="export[mapping]" rows="3"><?php foreach ($config['mapping'] as $source => $destination) { echo $escape($source . ' | ' . $destination) . "\n"; } ?></textarea></label>
        <label class="span-2"><span>Additional outputs: format | relative filename (up to 9, same public fields)</span><textarea name="export[destinations]" rows="3"><?php foreach ($config['destinations'] as $destination) { echo $escape($destination['format'] . ' | ' . $destination['filename']) . "\n"; } ?></textarea></label>
        <label class="span-2"><span>Filters (AND): field | operator | value</span><textarea name="export[filters]" rows="4"><?php foreach ($config['filters'] as $filter) { echo $escape($filter['field'] . ' | ' . $filter['operator'] . ' | ' . $filter['value']) . "\n"; } ?></textarea><small>Operators: eq, ne, contains, starts_with, gt, gte, lt, lte, empty, not_empty. Leave the last value empty for empty/not_empty.</small></label>
        <label><span>Sort by</span><select name="export[sort_by]">
            <?php foreach (array_unique(['id', ...$config['fields']]) as $field): ?><option value="<?= $escape($field) ?>"<?= $config['sort_by'] === $field ? ' selected' : '' ?>><?= $escape($field) ?></option><?php endforeach; ?>
        </select></label>
        <label><span>Sort direction</span><select name="export[sort_direction]"><option value="asc"<?= $config['sort_direction'] === 'asc' ? ' selected' : '' ?>>Ascending</option><option value="desc"<?= $config['sort_direction'] === 'desc' ? ' selected' : '' ?>>Descending</option></select></label>
        <label><span>Created from (UTC)</span><input type="date" name="export[date_from]" value="<?= $escape($config['date_from']) ?>"></label>
        <label><span>Created through (UTC)</span><input type="date" name="export[date_to]" value="<?= $escape($config['date_to']) ?>"></label>
        <label><span>Null / missing values</span><select name="export[null_values]">
            <?php foreach (['null' => 'Keep null', 'empty' => 'Empty string', 'omit' => 'Omit field'] as $key => $label): ?><option value="<?= $key ?>"<?= $config['null_values'] === $key ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
        </select></label>
        <label><span>Empty strings</span><select name="export[empty_values]">
            <?php foreach (['keep' => 'Keep empty', 'null' => 'Treat as null', 'omit' => 'Omit field'] as $key => $label): ?><option value="<?= $key ?>"<?= $config['empty_values'] === $key ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
        </select></label>
        <label class="checkbox-label"><input type="checkbox" name="export[pretty]" value="1"<?= $config['pretty'] ? ' checked' : '' ?>><span>Pretty-print JSON</span></label>
        <label class="checkbox-label"><input type="checkbox" name="export[metadata]" value="1"<?= $config['metadata'] ? ' checked' : '' ?>><span>Include metadata (JSON, JSONL, XML)</span></label>
        <label class="checkbox-label"><input type="checkbox" name="export[timestamp]" value="1"<?= $config['timestamp'] ? ' checked' : '' ?>><span>Include export timestamp (ignored for change detection)</span></label>
        <fieldset class="field-picker span-2"><legend>Automatic triggers</legend>
            <?php foreach (['schedule' => 'Scheduled interval', 'create' => 'Submission creation', 'approval' => 'Approval changes', 'update' => 'Payload updates', 'delete' => 'Deletion / retention', 'webhook' => 'Authenticated webhook'] as $key => $label): ?>
                <label class="checkbox-label"><input type="checkbox" name="export[triggers][]" value="<?= $key ?>"<?= in_array($key, $config['triggers'], true) ? ' checked' : '' ?>><span><?= $label ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <label><span>Debounce in seconds (0–3600)</span><input type="number" min="0" max="3600" name="export[debounce_seconds]" value="<?= (int) $config['debounce_seconds'] ?>"></label>
        <label><span>Webhook token environment variable</span><input name="export[webhook_token_env]" value="<?= $escape($config['webhook_token_env']) ?>" placeholder="FORMFLOW_EXPORT_WEBHOOK_DIRECTORY"></label>
        <label><span>Interval in minutes (5–10080)</span><input type="number" min="5" max="10080" name="export[interval_minutes]" value="<?= (int) $config['interval_minutes'] ?>" required></label>
        <label><span>Custom cron schedule (optional, five numeric fields, UTC)</span><input name="export[cron]" value="<?= $escape($config['cron']) ?>" placeholder="0 */3 * * *"><small>The interval remains the minimum spacing between automatic jobs.</small></label>
        <label><span>Retained export versions (0 disables new versions, maximum 100)</span><input type="number" min="0" max="100" name="export[version_limit]" value="<?= (int) $config['version_limit'] ?>"></label>
        <label class="span-2"><span>Git repository URL (optional, HTTPS or SSH, without credentials)</span><input name="export[repository]" value="<?= $escape($config['repository']) ?>"></label>
        <label><span>Existing target branch</span><input name="export[branch]" value="<?= $escape($config['branch']) ?>" required></label>
        <label><span>Target directory in repository</span><input name="export[target_directory]" value="<?= $escape($config['target_directory']) ?>"></label>
        <label><span>HTTPS Git username (provider account or oauth2)</span><input name="export[username]" value="<?= $escape($config['username']) ?>" required></label>
        <label><span>Token environment variable (optional)</span><input name="export[token_env]" value="<?= $escape($config['token_env']) ?>" placeholder="FORMFLOW_GIT_TOKEN_DIRECTORY"></label>
        <label><span>Commit message ({form_id}, {count}, {date})</span><input name="export[commit_message]" value="<?= $escape($config['commit_message']) ?>"></label>
        <fieldset class="field-picker span-2"><legend>Additional delivery destinations</legend>
            <p class="muted">Enable and configure destinations below. Credentials and key paths must reference server environment variables. Unchecking a destination stops future deliveries and keeps previously published copies.</p>
            <?php
            $deliveryFields = [
                'git' => ['repository' => 'Repository URL', 'branch' => 'Branch', 'target_directory' => 'Target directory', 'username' => 'HTTPS username', 'token_env' => 'Git token variable (FORMFLOW_GIT_TOKEN_...)', 'commit_message' => 'Commit message'],
                's3' => ['endpoint' => 'HTTPS endpoint origin', 'bucket' => 'Bucket', 'region' => 'Region', 'directory' => 'Object prefix', 'access_key_env' => 'Access key variable', 'secret_key_env' => 'Secret key variable', 'session_token_env' => 'Session token variable (optional)'],
                'sftp' => ['host' => 'Hostname', 'port' => 'Port', 'username' => 'SSH username', 'directory' => 'Absolute target directory', 'private_key_env' => 'Private key path variable', 'known_hosts_env' => 'Known hosts path variable'],
                'cloudflare' => ['account_id' => 'Cloudflare account ID', 'project' => 'Dedicated Pages project', 'branch' => 'Branch', 'directory' => 'Asset prefix', 'token_env' => 'API token variable'],
            ];
            $deliveryDefaults = ['git' => ['branch' => 'main', 'target_directory' => 'data', 'username' => 'oauth2', 'commit_message' => 'Update {form_id} export ({count} records)'], 's3' => ['region' => 'us-east-1'], 'sftp' => ['port' => '22'], 'cloudflare' => ['branch' => 'main']];
            $deliveryRows = [];
            foreach ($config['deliveries'] as $target) { $deliveryRows[] = $target + ['configured' => true]; }
            foreach (array_keys($deliveryFields) as $type) { $deliveryRows[] = ['type' => $type, 'configured' => false]; }
            ?>
            <?php foreach ($deliveryRows as $index => $target): $type = $target['type']; ?>
                <details<?= $target['configured'] ? ' open' : '' ?>>
                    <summary><?= $target['configured'] ? 'Configured ' : 'Add ' ?><?= $escape(strtoupper($type)) ?> destination</summary>
                    <input type="hidden" name="export[deliveries][<?= $index ?>][type]" value="<?= $escape($type) ?>">
                    <label class="checkbox-label"><input type="checkbox" name="export[deliveries][<?= $index ?>][enabled]" value="1"<?= $target['configured'] ? ' checked' : '' ?>><span>Enable this destination</span></label>
                    <div class="form-grid">
                    <?php foreach ($deliveryFields[$type] as $key => $label): ?>
                        <label><span><?= $escape($label) ?></span><input name="export[deliveries][<?= $index ?>][<?= $escape($key) ?>]" value="<?= $escape($target[$key] ?? $deliveryDefaults[$type][$key] ?? '') ?>"></label>
                    <?php endforeach; ?>
                    </div>
                    <?php if ($type === 'cloudflare'): ?><label class="checkbox-label"><input type="checkbox" name="export[deliveries][<?= $index ?>][dedicated_project]" value="1"<?= !empty($target['dedicated_project']) ? ' checked' : '' ?>><span>This Pages project serves only FormFlow export files. Direct deployments replace its entire content.</span></label><?php endif; ?>
                </details>
            <?php endforeach; ?>
        </fieldset>
    </div>
    <p class="muted">SSH uses server-managed keys and known_hosts. Tokens must be configured on the server. Save settings before using the actions below. The worker groups changes within the selected interval, which also limits event-triggered runs. With no automatic triggers selected, only manual runs are used. CSV keeps fixed columns and represents missing/null values as empty cells.</p>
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
        <dt>Next scheduled attempt</dt><dd><?= $config['enabled'] && $config['triggers'] !== [] && isset($state['next_run']) ? $escape(gmdate('c', (int) $state['next_run'])) : ($config['enabled'] ? ($config['triggers'] === [] ? 'Manual only' : 'Waiting for selected trigger / worker') : 'Disabled') ?></dd>
        <dt>Records / file size</dt><dd><?= (int) ($state['record_count'] ?? 0) ?> records / <?= (int) ($state['file_size'] ?? 0) ?> bytes</dd>
        <dt>Consecutive failures</dt><dd><?= (int) ($state['failures'] ?? 0) ?></dd>
        <dt>Last error</dt><dd><?= $escape($state['error'] ?? 'None') ?></dd>
        <dt>Process peak memory</dt><dd><?= (int) ($state['memory_peak_bytes'] ?? 0) ?> bytes</dd>
        <dt>Last attempt duration</dt><dd><?= (int) ($state['duration_ms'] ?? 0) ?> ms</dd>
    </dl>
    <h3>Generated files</h3>
    <ul><?php foreach ($state['files'] ?? [] as $filename => $file): ?><li><?= $escape($filename) ?> — <?= (int) $file['record_count'] ?> records, <?= (int) $file['file_size'] ?> bytes, SHA-256 <?= $escape($file['checksum']) ?></li><?php endforeach; ?></ul>
    <h3>Delivery status</h3>
    <ul><?php foreach ($state['destinations'] ?? [] as $target): ?><li>#<?= (int) ($target['position'] ?? 0) ?> <?= $escape($target['type']) ?> — last success <?= $escape($target['last_success'] ?? 'Never') ?> <?= $escape($target['error'] ?? '') ?></li><?php endforeach; ?></ul>
    <h3>Retained local versions</h3>
    <p class="muted">Versions contain previously published data. Stored privately under storage/export-versions; include them in your erasure and retention process.</p>
    <ul><?php foreach ($versions as $version): ?><li><?= $escape($version['created_at']) ?> — <?= $escape($version['id']) ?> (<?= count($version['files']) ?> files)</li><?php endforeach; ?></ul>
    <h3>Recent operations (last 100)</h3>
    <ul><?php foreach (array_reverse($state['history'] ?? []) as $entry): ?><li><?= $escape($entry['at']) ?> — <?= $escape($entry['result']) ?> <?= $escape($entry['error'] ?? '') ?> — <?= (int) ($entry['duration_ms'] ?? 0) ?> ms / <?= (int) ($entry['memory_peak_bytes'] ?? 0) ?> peak bytes / <?= (int) ($entry['record_count'] ?? 0) ?> records / <?= (int) ($entry['file_size'] ?? 0) ?> bytes</li><?php endforeach; ?></ul>
</div>
