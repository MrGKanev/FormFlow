<?php
/** @var string|null $error */
/** @var bool $saved */
/** @var array<string, mixed> $settings */
/** @var string $csrfToken */
/** @var array{path: string, type: string, built_at: int}|null $geoipDatabase */
/** @var bool $geoipSaved */
$value = static fn (string $key): string => htmlspecialchars((string) ($settings[$key] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<div class="page-header">
    <div>
        <p class="page-kicker">Settings</p>
        <h1>Integrations</h1>
        <p class="page-meta">Send new submissions to the tools your team already uses.</p>
    </div>
</div>

<?php $settingsSection = 'integrations'; require __DIR__ . '/_settings-nav.php'; ?>

<?php if ($saved): ?>
    <p class="banner success">Integrations saved.</p>
<?php endif; ?>

<?php if ($geoipSaved): ?>
    <p class="banner success">Geolocation database imported.</p>
<?php endif; ?>

<?php if ($error !== null): ?>
    <p class="banner error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

<form method="POST" action="/admin/integrations" class="settings-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <div class="settings-grid">
        <section class="panel">
            <div class="section-heading"><h2>Discord</h2></div>
            <label>
                <span>Webhook URL</span>
                <input type="url" name="discord_webhook_url" value="<?= $value('discord_webhook_url') ?>" placeholder="https://discord.com/api/webhooks/...">
            </label>
        </section>
        <section class="panel">
            <div class="section-heading"><h2>Slack</h2></div>
            <label>
                <span>Incoming webhook URL</span>
                <input type="url" name="slack_webhook_url" value="<?= $value('slack_webhook_url') ?>" placeholder="https://hooks.slack.com/services/...">
            </label>
        </section>
        <section class="panel">
            <div class="section-heading"><h2>Telegram</h2></div>
            <div class="form-grid">
                <label class="span-2"><span>Bot token</span><input type="password" name="telegram_bot_token" value="<?= $value('telegram_bot_token') ?>" autocomplete="new-password"></label>
                <label class="span-2"><span>Chat ID</span><input type="text" name="telegram_chat_id" value="<?= $value('telegram_chat_id') ?>" placeholder="-1001234567890"></label>
            </div>
        </section>
        <section class="panel">
            <div class="section-heading"><h2>Generic webhook</h2></div>
            <label>
                <span>Webhook URL</span>
                <input type="url" name="generic_webhook_url" value="<?= $value('generic_webhook_url') ?>" placeholder="https://hooks.example.com/formflow">
            </label>
            <p class="muted">Receives JSON with <code>form_id</code> and <code>fields</code>; useful for Zapier, Make, n8n, or custom services.</p>
        </section>
    </div>
    <div class="form-actions settings-actions"><button type="submit">Save integrations</button></div>
</form>

<section class="panel">
    <div class="section-heading"><h2 id="geoip-heading">MaxMind geolocation</h2></div>
    <?php if ($geoipDatabase !== null): ?>
        <p>Installed: <?= htmlspecialchars($geoipDatabase['type'], ENT_QUOTES, 'UTF-8') ?>, built <time datetime="<?= gmdate('c', $geoipDatabase['built_at']) ?>"><?= gmdate('Y-m-d', $geoipDatabase['built_at']) ?> UTC</time>.</p>
        <?php if ($geoipDatabase['built_at'] < time() - 30 * 86400): ?><p class="banner error">The geolocation database is over 30 days old. Update it to keep location data current.</p><?php endif; ?>
    <?php else: ?>
        <p>No valid geolocation database is installed.</p>
    <?php endif; ?>
    <p class="muted">Importing a database does not enable geolocation. Enable it separately in each form's settings; it is off by default. Existing IP hashes cannot be used to locate old submissions.</p>
    <p class="muted">Download a GeoLite2 City or Country database in MMDB format from your <a href="https://www.maxmind.com/en/geolite-free-ip-geolocation-data" target="_blank" rel="noopener noreferrer">MaxMind account</a>, extract the .mmdb file, and import it here. Replace it regularly to keep it current. Maximum file size: 128 MiB; your server upload limits may be lower.</p>
    <form method="post" action="/admin/integrations/geoip" enctype="multipart/form-data" aria-labelledby="geoip-heading">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <label><span>MaxMind database (.mmdb)</span><input type="file" name="geoip_database" accept=".mmdb" required></label>
        <div class="form-actions"><button type="submit">Import database</button></div>
    </form>
    <p class="muted">This product includes GeoLite data created by <a href="https://www.maxmind.com/" target="_blank" rel="noopener noreferrer">MaxMind</a>.</p>
</section>
