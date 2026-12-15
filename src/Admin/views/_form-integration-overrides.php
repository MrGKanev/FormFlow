<?php
/** @var \Closure(string): string $value */
/** @var \Closure(string): string $globalStatus */
?>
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
