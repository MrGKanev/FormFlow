<?php
/** @var array<string, mixed> $values */
$ruleValue = static fn (string $key): string => htmlspecialchars((string) ($values[$key] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<div class="span-2">
    <h2>Field validation</h2>
    <p id="field-rules-help" class="muted">Optional: one rule per line in this order: field name | type (text, email, number or choice) | required or optional | maximum length | choices separated by commas. Leave choices empty unless the type is choice.</p>
    <p class="muted">Example: <code>email | email | required | 200 |</code><br><code>topic | choice | required | 50 | Sales, Support</code></p>
    <label><span>Field rules</span><textarea name="field_rules" rows="4" aria-describedby="field-rules-help"><?= $ruleValue('field_rules') ?></textarea></label>
</div>
<div class="span-2">
    <h2>Conditional delivery</h2>
    <p id="routing-rules-help" class="muted">Optional: one rule per line: field name | matching value | recipient email | channels. Channels can be discord, slack, telegram or generic, separated by commas; use none to disable notifications. Leave recipient or channels empty to keep the form default. The first matching rule is used.</p>
    <p class="muted">Example: <code>topic | Sales | sales@example.com | slack</code></p>
    <label><span>Routing rules</span><textarea name="routing_rules" rows="4" aria-describedby="routing-rules-help"><?= $ruleValue('routing_rules') ?></textarea></label>
</div>
