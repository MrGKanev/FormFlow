<?php
/** @var \Closure(string): string $captchaSelected */
?>
<option value="none"<?= $captchaSelected('none') ?>>None</option>
<option value="turnstile"<?= $captchaSelected('turnstile') ?>>Cloudflare Turnstile</option>
<option value="hcaptcha"<?= $captchaSelected('hcaptcha') ?>>hCaptcha</option>
<option value="recaptcha"<?= $captchaSelected('recaptcha') ?>>Google reCAPTCHA v2</option>
<option value="friendlycaptcha"<?= $captchaSelected('friendlycaptcha') ?>>Friendly Captcha</option>
