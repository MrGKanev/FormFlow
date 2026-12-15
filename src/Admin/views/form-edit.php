<?php
/** @var string|null $error */
/** @var string $formId */
/** @var string $csrfToken */
/** @var array<string, mixed> $values */
/** @var array<string, mixed> $integrationSettings */
$value = static fn (string $key, string $default = ''): string => htmlspecialchars(
    (string) ($values[$key] ?? $default),
    ENT_QUOTES,
    'UTF-8'
);
$deliveryChannels = is_array($values['delivery_channels'] ?? null)
    ? $values['delivery_channels']
    : [];
$captchaProvider = (string) ($values['captcha_provider'] ?? 'none');
$captchaSelected = static fn (string $provider): string => $captchaProvider === $provider ? ' selected' : '';
$globalStatus = static fn (string $key): string => (string) ($integrationSettings[$key] ?? '') !== ''
    ? 'global configured'
    : 'no global default';
?>
<div class="page-header">
    <div>
        <p class="page-kicker">Configuration</p>
        <h1>Edit <?= htmlspecialchars($formId, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="page-meta">Changes are stored as a database-backed form configuration.</p>
    </div>
    <div class="header-actions">
        <a href="/admin/forms/<?= rawurlencode($formId) ?>/exports" class="button secondary">Export &amp; Synchronization</a>
        <a href="/admin/forms" class="button secondary">Back to forms</a>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="banner error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<form method="POST" action="/admin/forms/<?= rawurlencode($formId) ?>/edit">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="uploads_controlled" value="1">
    <div class="form-grid">
        <label>
            <span>Form name</span>
            <input type="text" name="form_name" value="<?= $value('form_name', $formId) ?>" required maxlength="120">
        </label>
        <label>
            <span>Recipient email</span>
            <input type="email" name="recipient" value="<?= $value('recipient') ?>" required>
        </label>
        <label>
            <span>Email subject</span>
            <input type="text" name="subject" value="<?= $value('subject') ?>">
        </label>
        <label class="span-2">
            <span>Allowed origins</span>
            <textarea name="allowed_origins" rows="3" required><?= $value('allowed_origins') ?></textarea>
        </label>
        <label>
            <span>Success redirect</span>
            <input type="url" name="success_redirect" value="<?= $value('success_redirect') ?>">
        </label>
        <label>
            <span>Daily limit</span>
            <input type="number" name="daily_limit" min="1" value="<?= $value('daily_limit', '200') ?>">
        </label>
        <label>
            <span>Per-IP max</span>
            <input type="number" name="rate_limit_max" min="1" value="<?= $value('rate_limit_max', '5') ?>">
        </label>
        <label>
            <span>Window minutes</span>
            <input type="number" name="rate_limit_window" min="1" value="<?= $value('rate_limit_window', '10') ?>">
        </label>
        <label>
            <span>CAPTCHA provider</span>
            <select name="captcha_provider">
                <option value="none"<?= $captchaSelected('none') ?>>None</option>
                <option value="turnstile"<?= $captchaSelected('turnstile') ?>>Cloudflare Turnstile</option>
                <option value="hcaptcha"<?= $captchaSelected('hcaptcha') ?>>hCaptcha</option>
                <option value="recaptcha"<?= $captchaSelected('recaptcha') ?>>Google reCAPTCHA v2</option>
                <option value="friendlycaptcha"<?= $captchaSelected('friendlycaptcha') ?>>Friendly Captcha</option>
            </select>
        </label>
        <label class="checkbox-label">
            <input type="checkbox" name="require_api_key" value="1"<?= !empty($values['require_api_key']) ? ' checked' : '' ?>>
            <span>Require API key</span>
        </label>
        <label class="checkbox-label">
            <input type="checkbox" name="geolocation_enabled" value="1"<?= !empty($values['geolocation_enabled']) ? ' checked' : '' ?>>
            <span>Save approximate country and city (requires a GeoLite database)</span>
        </label>
        <label class="span-2">
            <span>Blocked patterns</span>
            <textarea name="blocked_patterns" rows="3"><?= $value('blocked_patterns') ?></textarea>
        </label>
        <label>
            <span>Honeypot field name (optional)</span>
            <input type="text" name="honeypot_field" maxlength="64" pattern="[A-Za-z][A-Za-z0-9_-]*" value="<?= $value('honeypot_field') ?>">
        </label>
        <label>
            <span>Minimum fill time in seconds (0 = off)</span>
            <input type="number" name="min_fill_seconds" min="0" max="600" value="<?= $value('min_fill_seconds', '0') ?>">
        </label>
        <?php require __DIR__ . '/_form-rules.php'; ?>
        <label>
            <span>Max upload size (MB)</span>
            <input type="number" name="upload_max_file_size_mb" min="1" max="100" value="<?= $value('upload_max_file_size_mb', '10') ?>">
        </label>
        <label class="checkbox-label">
            <input type="checkbox" name="uploads_enabled" value="1"<?= !empty($values['uploads_enabled']) ? ' checked' : '' ?>>
            <span>Accept file uploads</span>
        </label>
        <label>
            <span>Max uploaded files</span>
            <input type="number" name="upload_max_files" min="1" max="20" value="<?= $value('upload_max_files', '3') ?>">
        </label>
        <label class="span-2">
            <span>Allowed file extensions</span>
            <textarea name="upload_allowed_extensions" rows="3"><?= $value('upload_allowed_extensions') ?></textarea>
        </label>
        <fieldset class="field-picker span-2">
            <legend>Delivery channels</legend>
            <p class="muted">Only enabled integrations are used. Configure their endpoints in Settings → Integrations.</p>
            <div class="option-grid">
                <?php foreach (['discord' => 'Discord', 'slack' => 'Slack', 'telegram' => 'Telegram', 'generic' => 'Generic webhook'] as $channel => $label): ?>
                    <label class="checkbox-label option-check">
                        <input type="checkbox" name="delivery_channels[]" value="<?= $channel ?>"<?= in_array($channel, $deliveryChannels, true) ? ' checked' : '' ?>>
                        <span><?= $label ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <fieldset class="field-picker span-2 auto-reply-fields">
            <legend>Automatic reply</legend>
            <p class="muted">Sent when the payload contains a valid <code>email</code> field. Available placeholders include <code>{{name}}</code>, <code>{{email}}</code>, and <code>{{form_id}}</code>.</p>
            <label class="checkbox-label option-check auto-reply-toggle">
                <input type="checkbox" name="auto_reply_enabled" value="1"<?= !empty($values['auto_reply_enabled']) ? ' checked' : '' ?>>
                <span>Enable automatic reply</span>
            </label>
            <div class="form-grid">
                <label class="span-2"><span>Reply subject</span><input type="text" name="auto_reply_subject" maxlength="180" value="<?= $value('auto_reply_subject') ?>"></label>
                <label class="span-2"><span>Reply message</span><textarea name="auto_reply_body" rows="6"><?= $value('auto_reply_body') ?></textarea></label>
                <label><span>Default language (fallback)</span><input type="text" name="default_language" maxlength="20" placeholder="en" value="<?= $value('default_language') ?>"></label>
                <label class="span-2"><span>Translations (JSON, optional)</span><textarea name="translations_json" rows="8" spellcheck="false" placeholder='{"de": {"subject": "Neue Nachricht von {{name}}", "auto_reply_subject": "Danke", "auto_reply_body": "Hallo {{name}}"}}'><?= $value('translations_json') ?></textarea></label>
                <p class="muted span-2">Visitors choose a language with a <code>language</code>, <code>lang</code> or <code>locale</code> form field. Missing texts fall back to the default language, then to the texts above. Placeholders such as <code>{{name}}</code> are plain text substitutions.</p>
            </div>
        </fieldset>
        <fieldset class="field-picker span-2">
            <legend>Per-form integration overrides</legend>
            <p class="muted">Leave blank to use the global endpoint for a selected channel.</p>
            <div class="form-grid">
                <label>
                    <span>Discord webhook URL <small><?= $globalStatus('discord_webhook_url') ?></small></span>
                    <input type="url" name="discord_webhook_url" value="<?= $value('discord_webhook_url') ?>" placeholder="https://discord.com/api/webhooks/...">
                </label>
                <label>
                    <span>Slack webhook URL <small><?= $globalStatus('slack_webhook_url') ?></small></span>
                    <input type="url" name="slack_webhook_url" value="<?= $value('slack_webhook_url') ?>" placeholder="https://hooks.slack.com/services/...">
                </label>
                <label>
                    <span>Generic webhook URL <small><?= $globalStatus('generic_webhook_url') ?></small></span>
                    <input type="url" name="generic_webhook_url" value="<?= $value('generic_webhook_url') ?>" placeholder="https://hooks.example.com/formflow">
                </label>
                <label>
                    <span>Telegram bot token <small><?= $globalStatus('telegram_bot_token') ?></small></span>
                    <input type="text" name="telegram_bot_token" value="<?= $value('telegram_bot_token') ?>">
                </label>
                <label>
                    <span>Telegram chat ID <small><?= $globalStatus('telegram_chat_id') ?></small></span>
                    <input type="text" name="telegram_chat_id" value="<?= $value('telegram_chat_id') ?>">
                </label>
            </div>
        </fieldset>
    </div>
    <div class="form-actions">
        <button type="submit">Save form</button>
    </div>
</form>
