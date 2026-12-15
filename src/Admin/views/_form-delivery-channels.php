<?php
/** @var list<string> $deliveryChannels */
?>
<p class="muted">Only enabled integrations are used. Configure their endpoints in Settings → Integrations.</p>
<div class="option-grid">
    <?php foreach (['discord' => 'Discord', 'slack' => 'Slack', 'telegram' => 'Telegram', 'generic' => 'Generic webhook'] as $channel => $label): ?>
        <label class="checkbox-label option-check">
            <input type="checkbox" name="delivery_channels[]" value="<?= $channel ?>"<?= in_array($channel, $deliveryChannels, true) ? ' checked' : '' ?>>
            <span><?= $label ?></span>
        </label>
    <?php endforeach; ?>
</div>
