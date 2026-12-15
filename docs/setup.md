# Setup

## Install

```bash
composer install
cp .env.example .env      # SMTP/CAPTCHA values, or edit later in /admin/settings
php -S localhost:8080 -t public
```

`/health` is a public liveness check (status and timestamp only; `?format=json` for JSON).
Starter forms live in `config/forms.php`; create more in `/admin/forms`.

## Admin access

Set in `.env`: `ADMIN_USERNAME`, `ADMIN_PASSWORD_HASH`
(`php -r "echo password_hash('...', PASSWORD_DEFAULT), PHP_EOL;"`), and allow at least
one IP/CIDR in `config/admin.php` (`allowed_ips`) or `/admin/whitelist`.
Optional 2FA: `ADMIN_TOTP_SECRET`. Sessions are bound to the account's credentials, so
password/TOTP changes force a re-login.

Main pages: `/admin` (submissions), `/admin/analytics`, `/admin/forms`, `/admin/settings`,
`/admin/integrations`, `/admin/delivery` (logs, replay), `/admin/system` (status),
`/admin/users`, `/admin/audit`, `/admin/backup`, `/admin/config/export|import`.
The configuration export never contains credentials (SMTP, CAPTCHA, webhook URLs, tokens, secrets, per-form
overrides); importing a file keeps the values already stored on the server. Use the backup for a full copy.

## Docker

```bash
mkdir -p storage/runtime storage/uploads
sudo chown -R 33:33 storage
docker compose up -d --build
```

- Read-only image; writable `storage/` holds SQLite, uploads and `storage/runtime/.env`.
  Keep the `formflow-config` volume when recreating the container.
- A `worker` service runs mail/webhook jobs every minute and a verified daily backup
  (`FORMFLOW_AUTO_BACKUP=0` disables it; `FORMFLOW_AUTO_RETENTION=1` enables daily retention).
  Backups live in the `formflow-backups` volume on the same host — copy them off-site.
- Without Docker use `deploy/nginx.conf` and keep `storage/` outside the web root.
- GeoLite auto-update: put `GEOIPUPDATE_ACCOUNT_ID` and `GEOIPUPDATE_LICENSE_KEY` in a private
  `.env.geoip`, then `docker compose --env-file .env.geoip --profile geoip up -d`.

## Per-form configuration

Recipient, `allowed_origins`, `subject`, `success_redirect`, `captcha_provider`,
`require_api_key` (key sent as `_key`; generated for new forms), `rate_limit_per_ip`,
`daily_limit`, `blocked_patterns`, upload limits (1–100 MB, 1–20 files, extension allow-list),
`delivery_channels`, per-form integration overrides, `geolocation_enabled`, and `auto_reply`
(`{{field}}` placeholders, sent only when a valid `email` exists).

- **Field rules:** `name | text/email/number/choice | required/optional | max length | choices`
  (choices are comma separated and cannot contain `,` or `|`). Rules run only after the origin, API key,
  honeypot, spam, CAPTCHA and rate-limit checks, so bots get no validation feedback. An uploaded file
  satisfies a `required` rule for its field.
- **Routing rules:** `field | value | recipient | channels` (first match wins; `none` disables webhooks).
  Matching ignores case and surrounding spaces, and a multi-select field matches when any selected option equals the value.
- Admin notes (5,000 chars) and tags are private: never emailed or sent to webhooks.
- The submissions list filters by exact tag (`tag=`) and bulk-adds or removes one tag; each submission page
  shows a history of who changed its status, approval, notes or tags (note text itself is never copied there).
- **Translations:** the notification subject and the auto-reply support `{{field}}` placeholders (plain text,
  nothing is evaluated) and per-language texts. Set a default language and a JSON object such as
  `{"de": {"subject": "...", "auto_reply_subject": "...", "auto_reply_body": "..."}}`. The visitor's language comes from
  a `language`, `lang` or `locale` field; each text falls back to the default language, then to the base text.
- System fields (`_key`, `_website`, CAPTCHA responses, `csrf_token`) are never stored.

## Global configuration

Edit in `/admin/settings` (writes `.env`, `config/admin.php`, `config/security.php`).

| Area | Settings |
|---|---|
| SMTP | `SMTP_HOST/PORT/ENCRYPTION/USERNAME/PASSWORD`, `MAIL_FROM`, `MAIL_FROM_NAME`; `MAILER_DSN` overrides |
| Integrations | `DISCORD_WEBHOOK_URL`, `SLACK_WEBHOOK_URL`, `TELEGRAM_BOT_TOKEN` + `TELEGRAM_CHAT_ID`, `GENERIC_WEBHOOK_URL` (`{"form_id","fields"}`) |
| CAPTCHA | `TURNSTILE_*`, `HCAPTCHA_*`, `RECAPTCHA_*`, `FRIENDLY_CAPTCHA_*` (`_SECRET`/`_SITE_KEY`) |
| Blocklist | `config/security.php` (IPs/IPv4 CIDRs) |

Uploads are stored in `storage/uploads` (payload keeps metadata only) and removed with their submission.
Geolocation is off by default; import a MaxMind GeoLite MMDB in `/admin/integrations` and enable it per form.
Raw IPs are never stored.

## Protections

Allowed origins/referer, honeypot `_website`, CAPTCHA, API key, per-IP rate limit, daily cap,
IP blocklist, keyword filter. At most 200 blocked spam submissions are stored per form per UTC day.

Two optional per-form checks (config keys or the form's admin page), both off by default:

- `honeypot_field` (e.g. `nickname`): a hidden input your page adds and humans leave empty. A filled value is
  accepted silently and logged as `blocked_honeypot`, like `_website`. The field is never stored or mailed.
- `min_fill_seconds` (1-600): your page adds a hidden `_ts` input holding the unix time (seconds) when the form
  was shown, e.g. `<input type="hidden" name="_ts" id="ts">` with `ts.value = Math.floor(Date.now()/1000)`.
  A missing or malformed `_ts` is treated as a bot (silent, `blocked_spam`); a stamp younger than the minimum
  (or ahead of the server clock) gets a visible 422 so a fast human can retry. `_ts` is client-supplied and
  can be forged, so this only deters bots that submit instantly; keep it with CAPTCHA, not instead of it.

**Admin login:** attempts are limited per client IP and also per username (case-insensitive, unknown names
included), using the same maximum and window from Settings. Once an account reaches the limit it is locked from
every address until the window passes, so someone who knows the username can keep it locked; the per-IP limit
bounds how fast. Changing the admin password (Settings or recovery token) ends the current session and issues a
new session id.

**Reverse proxy:** IP checks use `REMOTE_ADDR`. Behind Cloudflare/nginx set up `real_ip` or list
`trusted_proxies` in `config/security.php`; forwarded headers are only read from trusted proxies.
