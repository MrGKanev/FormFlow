# formflow

Minimal self-hosted PHP backend for accepting HTML forms (like Web3Forms/Formspree), without a heavy framework.

## Highlights

- Self-hosted form endpoints for static sites, landing pages, portfolios, and client projects.
- Per-form recipients, redirects, rate limits, upload rules, API-key protection, and notification destinations.
- Selectable CAPTCHA providers: Cloudflare Turnstile, hCaptcha, Google reCAPTCHA v2, and Friendly Captcha.
- Built-in spam controls: honeypot field, keyword filtering, allowed origins/referers, daily caps, and global IP blocklist.
- Delivery integrations for email plus Discord, Slack, Telegram, and generic webhooks, with per-form webhook overrides.
- Responsive light/dark admin workspace with source-backed analytics, saved submission views, webhook inspection/replay, form templates, automatic replies, CSV export, audit log, users, backups, and config import/export.

## Requirements

- PHP 8.4.1+ (including PHP 8.5)
- Composer
- PHP extensions: `curl`, `fileinfo`, `json`, `mbstring`, `pdo`, `pdo_sqlite`

## Installation

```bash
composer install
```

`composer.lock` is the source of truth for installed packages. Run `composer install` after dependency changes and before tests or deployments; `vendor/` is generated runtime state.

Alternatively, skip the wizard and configure by hand:

```bash
cp .env.example .env
```

Edit `.env` with real SMTP/CAPTCHA data, or use `/admin/settings` after install. You can keep starter forms in `config/forms.php` or create new forms from `/admin/forms`.

## Running locally

```bash
php -S localhost:8080 -t public
```

`GET /` returns a short public home page with links to the GitHub repository and `/health`. The admin panel is intentionally shown there only for localhost development.

Health check page:

```bash
open http://localhost:8080/health
```

Machine-readable health output:

```bash
curl -H "Accept: application/json" http://localhost:8080/health
# or
curl http://localhost:8080/health?format=json
```

`/health` is a public liveness endpoint. It intentionally exposes only the service status and timestamp, not installation, database, mail, CAPTCHA, or PHP configuration details.

Test submission (the `contact` form from `config/forms.php`):

```bash
curl -X POST http://localhost:8080/contact \
    -H "Origin: https://example.com" \
    -H "Accept: application/json" \
    -F "name=Gabriel" \
    -F "email=gabriel@example.com" \
    -F "message=Test submission"
```

If `contact` has an API key, also add `-F "_key=<the generated key>"`. Database-backed forms receive a key automatically when created; copy it from their integration snippet on `/admin/forms`.

By default `contact` has `'captcha_provider' => 'turnstile'`, and the command above does not send `cf-turnstile-response` - expect `422 CAPTCHA validation failed`. For a local smoke test without a real Cloudflare token, temporarily change it to `'captcha_provider' => 'none'` in `config/forms.php`, or send a valid token obtained from a real widget.

## Admin panel

Minimal admin panel for reviewing submissions, protected with login + IP whitelist.

Routes:

- `/admin` - dashboard with paginated submissions, keyboard search (`/`), date range filters, browser-local saved views, page size control, select-all bulk actions, and form analytics.
- `/admin/analytics` - 7/30/90-day submission trends, delivery rate, status breakdown, and top forms, optionally filtered by form.
- `/admin/forms` - review configured forms and copy integration snippets with one click. Snippets use `APP_URL`, so forms can submit from separate websites to one hosted FormFlow instance.
- `/admin/forms/new` - create a new database-backed form endpoint from contact, newsletter, support, or application templates.
- `/admin/forms/{id}/edit` - edit an existing form, storing changes as a database-backed configuration.
- `/admin/system` - operational status for storage, delivery queues, trusted proxy setup, and runtime checks.
- `/admin/login` - login form.
- `/admin/logout` - logout, redirect to `/admin/login`.
- `/admin/submissions/{id}` - details for a specific submission, with review, resend, and delete actions.
- `/admin/settings` - global configuration, organised into General, Delivery, Protection, Admin access, and Maintenance tabs.
- `/admin/integrations` - notification integrations for Discord, Slack, Telegram, and generic webhooks.
- `/admin/whitelist` - IP/CIDR access control for the admin panel, grouped under the Settings sub-navigation.
- `/admin/users` - create/delete additional admin users, grouped under the Settings sub-navigation.
- `/admin/audit` - recent admin actions, grouped under the Settings sub-navigation.
- `/admin/delivery` - email and integration delivery logs, including redacted endpoint inspection, retained payload preview, retry attempts, failures, and replay for newly recorded webhook deliveries.
- `/admin/export` - CSV export of submissions, respecting dashboard search/date/status/form filters.
- `/admin/backup` - download a SQLite database backup.
- `/admin/config/export` and `/admin/config/import` - move settings/forms/security config as JSON.
- `/admin/recovery?token=...` - one-time bootstrap password recovery path after generating a recovery token from settings.

Requires:

- `ADMIN_USERNAME` and `ADMIN_PASSWORD_HASH` in `.env` (the hash is generated with `php -r "echo password_hash('...', PASSWORD_DEFAULT), PHP_EOL;"`).
- At least one IP (or CIDR) in `config/admin.php` → `allowed_ips`, or an entry in the dynamic whitelist (the `admin_ip_whitelist` table in SQLite, managed via `/admin/whitelist`).

## Tests

```bash
composer install
composer validate --strict
composer audit --no-interaction
vendor/bin/phpunit
```

## Releases and versioning

`composer.json` is the single source of truth for the FormFlow version. The same value is displayed in the admin interface and returned by:

```bash
php bin/formflow --version
```

For a release, update only the `version` field in `composer.json`, refresh the lock metadata, commit the change, and create a matching tag:

```bash
composer update --lock --no-install --no-scripts
git tag -a v0.2.0 -m "FormFlow 0.2.0"
git push origin v0.2.0
```

## Operations

Prune old submissions using `RETENTION_DAYS` or an explicit value:

```bash
php bin/formflow retention:prune --days=180
```

Retry failed email deliveries:

```bash
php bin/formflow mail:retry-failed --limit=100
```

Email delivery can also be queued:

```dotenv
MAIL_DELIVERY_MODE=queue
```

Then run the mail worker from cron:

```bash
php bin/formflow mail:work --limit=100
```

New pending emails are processed before due failed emails. Automatic mail delivery consumes at most `MAIL_MAX_ATTEMPTS` (default 5) per cycle, including the first delivery attempt. Failed transports schedule exponential equal jitter: by default 30–60, 60–120, 120–240 and 240–480 seconds after successive failures. `MAIL_RETRY_BASE_DELAY_SECONDS` defaults to 60 and `MAIL_RETRY_MAX_DELAY_SECONDS` to 3600; the delay ceiling doubles up to that cap. Attempt counters and next-attempt timestamps persist across restarts. The worker does not sleep while waiting for a retry.

Exhausted deliveries, invalid payloads and missing/invalid recipients are terminal until explicitly retried. `mail:retry-failed` and Admin **Resend** start a fresh budget and bypass scheduled waiting, while still respecting a live worker claim. A crash consumes an attempt; an abandoned final attempt is marked terminal after the 15-minute claim lease expires. Scheduled retries are reported as `pending`, and terminal outcomes as `failed`, in worker summaries. Admin delivery and submission pages show the current attempt count and next retry.

Failed deliveries rotate by their last attempt so a broken item cannot continually occupy the first batch. Delivery remains at least once: a crash after SMTP acceptance can lead to a retry, so an exactly-once email guarantee is not provided.

Each worker run records its status, summary, last run and last successful run under `storage/runtime`, which is shown on `/admin/system`. A successful worker run means the run completed without terminal delivery failures; pending retries and individual delivery outcomes are reported separately.

Webhook delivery can stay synchronous, or be queued by setting:

```dotenv
WEBHOOK_DELIVERY_MODE=queue
```

Then run the worker from cron:

```bash
php bin/formflow webhooks:retry --limit=100
```

Example cron entries:

```cron
* * * * * cd /var/www/formflow && php bin/formflow mail:work --limit=100 >/dev/null 2>&1
* * * * * cd /var/www/formflow && php bin/formflow webhooks:retry --limit=100 >/dev/null 2>&1
15 3 * * * cd /var/www/formflow && php bin/formflow retention:prune --days=180 >/dev/null 2>&1
```

In queue mode, webhooks have at most three attempts. Network failures, HTTP 408/429 and 5xx responses retry; other HTTP failures finish immediately. Retry delays use exponential equal jitter (30–60 seconds after the first attempt, 60–120 after the second), capped at one hour. Valid `Retry-After` seconds or HTTP dates increase the delay, bounded to 24 hours. Redirects are not followed. Malformed stored payloads, including nonempty top-level JSON arrays or numeric top-level keys, fail without an outbound request. See [HTTP Retry-After semantics](https://www.rfc-editor.org/rfc/rfc9110.html#section-10.2.3).

Queued requests include `X-FormFlow-Delivery-ID`. The persisted random ID stays the same for automatic retries and crash recovery; receivers should retain processed IDs to avoid duplicate effects. Manual replay creates a new ID and requests another delivery. Delivery is at least once: a crash after receiver acceptance can resend the same ID, and receivers must implement deduplication to obtain that protection.

Synchronous library use also sends a stable ID across its immediate attempts and stops on permanent HTTP failures or a positive `Retry-After`, recording a failure for manual replay. Queue mode is recommended for scheduled retries that respect receiver delays.

### Delivery monitoring

```bash
php bin/formflow delivery:status
php bin/formflow delivery:check
```

Both commands emit JSON and exit with `0` when healthy or `1` when unhealthy. The snapshot includes pending/failed counts, the oldest pending delivery and its age, worker status and the last successful run. Pending work alerts when its age reaches `DELIVERY_QUEUE_MAX_AGE_SECONDS` (default 900), or a successful worker run is missing/stale according to `DELIVERY_WORKER_MAX_AGE_SECONDS` (default 900). Failed deliveries alert at `DELIVERY_FAILED_THRESHOLD` (default 1); a failed worker run also alerts. A worker left running beyond `DELIVERY_WORKER_MAX_AGE_SECONDS` alerts even when its queue is empty, so crashed runs remain visible.

For external monitoring, set a private random `OPERATIONS_API_TOKEN` and use HTTPS:

```bash
curl 'https://forms.example.com/api/delivery-status' \
  -H "Authorization: Bearer $OPERATIONS_API_TOKEN"
```

The protected GET endpoint returns the same status, disables caching, and responds with HTTP 503 when unhealthy. An empty token disables access. `/health` remains the public liveness check.

Optional email alerts require configured SMTP and `DELIVERY_ALERT_EMAIL`. Schedule `php bin/formflow delivery:check --notify` to send alerts; notification is opt-in, repeated incidents are suppressed for one hour, and recovery sends an update. Monitor the command's exit status independently because SMTP delivery can fail during an incident.

## Deployment

Docker:

```bash
mkdir -p storage/runtime storage/uploads
# If you already have a configured .env:
# cp .env storage/runtime/.env
sudo chown -R 33:33 storage
docker compose up -d --build
```

The included image serves `public/` through Apache with a read-only root filesystem. The writable `storage/` mount holds SQLite/uploads and `storage/runtime/.env`; the image links `.env` to that persistent file so installation and Settings can save configuration atomically. The named `formflow-config` volume persists PHP configuration files. Do not remove that volume when recreating the container. Keep the host storage directory writable by the container's `www-data` user (UID/GID 33). Container environment variables can override `.env`, so avoid duplicating Settings-managed values there. For PHP-FPM/nginx installs, use `deploy/nginx.conf` as a starting point and keep `storage/` outside the web root.

Compose also starts a `worker` that runs mail and webhook jobs once per minute and creates a backup at most once per 24 hours. It waits for the application health check and does not create an empty database before installation. Queue mode still has to be enabled in the application settings. Failed worker runs are shown in System status and container logs. Set `FORMFLOW_AUTO_BACKUP=0` for Compose to disable scheduled archives. Automatic deletion of submissions is disabled by default; set `FORMFLOW_AUTO_RETENTION=1` in the Compose environment to run the configured retention cleanup daily.

Scheduled archives are stored in the separate `formflow-backups` Docker volume and each one is restored to an isolated temporary directory and checked before it is marked successful. System status shows the last verified time and failed runs. Archives include credentials; restrict access. **This volume is on the same host, not an off-site backup**: copy archives to a protected external location and test a restore there regularly. Archives are not automatically deleted, so monitor available disk space and manage retention. GeoLite databases are not included and must be reimported or downloaded after restore.

To enable automatic GeoLite City updates, create a private `.env.geoip` file (outside version control) containing `GEOIPUPDATE_ACCOUNT_ID` and `GEOIPUPDATE_LICENSE_KEY` from MaxMind, ensure `storage/geoip` is writable by the updater and readable by the application, then run:

```bash
docker compose --env-file .env.geoip --profile geoip up -d
```

The optional official updater checks every 24 hours. FormFlow selects the valid installed City/Country database with the newest build date, whether imported manually or downloaded. Integrations shows the build date and warns after 30 days. If you switch from manual imports to the updater, remove any obsolete separately imported database in accordance with MaxMind's license. The updater does not enable geolocation for any form. See [MaxMind's updater documentation](https://maxmind.github.io/geoipupdate/doc/docker/); retain and protect the license key like a password.

## Configuration

- Forms can be created from `/admin/forms`. Starter/static forms can also live in `config/forms.php`.
- Per form: recipient, `allowed_origins`, `subject`, `success_redirect`, `captcha_provider`, `require_api_key`, `rate_limit_per_ip` (`max`, `window_minutes`), `daily_limit`, `blocked_patterns`, upload limits, `delivery_channels`, optional per-form integration overrides, and optional `auto_reply` (`enabled`, `subject`, `body`). Auto-reply templates support submitted-field placeholders such as `{{name}}` and `{{email}}`, plus `{{form_id}}`, and are sent only when the submission has a valid `email` field. Upload rules support a size limit (1–100 MB), file-count limit (1–20), and an optional allow-list of filename extensions. Form endpoints accept all submitted user fields; system fields such as `_key`, `_website`, `cf-turnstile-response`, `h-captcha-response`, `g-recaptcha-response`, `frc-captcha-response`, and `csrf_token` are not stored or emailed. A key is generated automatically with every new database-backed form and included in its integration snippet. New admin-created forms require the API key by default.
- Optional `field_rules` and `routing_rules` are configured in each form's advanced settings, or as newline-separated strings in a static form. Field rule format: `name | text/email/number/choice | required/optional | max length | choices`, e.g. `topic | choice | required | 50 | Sales, Support`. Configured text fields are checked server-side before delivery. Routing rule format: `field | exact value | recipient | channels`, e.g. `topic | Sales | sales@example.com | slack`. The first match wins; blank recipient or channels use the form defaults, and `none` disables webhook notifications for that route. The selected recipient is saved with each accepted submission so later rule changes do not redirect queued mail or manual resends. Rules do not validate uploads; routing values cannot contain `|`, and choices cannot contain `|` or commas.
- Submission details support administrator-only notes (up to 5,000 characters) and up to 10 comma-separated tags. Tags appear in the submission list; search covers both tags and notes. They are stored in the application database, included in backups and excluded from email and webhook payloads.
- Global app settings can be edited from `/admin/settings`. It writes selected values to `.env`, login-rate-limit values to `config/admin.php`, and the global IP blocklist to `config/security.php`. Saving one Settings tab preserves values configured in the other tabs.
- Optional MaxMind geolocation is **off by default for every form**. Download the GeoLite City or Country MMDB from your MaxMind account, extract the `.mmdb` file and import it under `/admin/integrations`, or use the optional updater described above. Enable geolocation in the settings of each form that needs it (`geolocation_enabled` for static form configuration). For new submissions on enabled forms, the local database supplies an approximate country and, with City data, city; raw IP addresses are not stored. Existing IP hashes cannot be reversed to locate old submissions. Imports are limited to 128 MiB and may also require larger PHP and reverse-proxy upload limits. This product includes GeoLite data created by [MaxMind](https://www.maxmind.com/).
- Mail can be configured with standard SMTP fields: `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION` (`tls`, `ssl`, or `none`), `SMTP_USERNAME`, `SMTP_PASSWORD`, `MAIL_FROM`, and `MAIL_FROM_NAME`. `MAILER_DSN` is still supported as an advanced override; when set, it takes precedence over the individual SMTP fields.
- Notification integrations are configured on `/admin/integrations`:
  - Discord: `DISCORD_WEBHOOK_URL`
  - Slack: `SLACK_WEBHOOK_URL`
  - Telegram: `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID`
  - Generic webhook: `GENERIC_WEBHOOK_URL`; receives `{"form_id":"…","fields":{…}}`, which works with Zapier, Make, n8n, or a custom service.
  Each form selects which delivery channels receive its submissions. New forms start with no selected delivery channels. A form can override the global Discord, Slack, Telegram, or generic webhook settings when it needs a form-specific destination; blank override fields use the global integration settings. If no delivery channels are selected, no integration notifications are sent. Webhooks use up to two total attempts in sync mode or three through `webhooks:retry` in queue mode, and the final result is visible in `/admin/delivery`. Delivery notifications never prevent a successfully stored submission from being accepted.
- File uploads are accepted from multipart forms and stored under `storage/uploads`; payloads store metadata only: original filename, stored basename, size, and MIME type. Admin users download uploads through the submission detail page instead of exposing filesystem paths. Deleting submissions or running retention cleanup removes attached upload files as well. Configure per-form size, count, and extension rules before exposing an upload field in the form markup. Dangerous executable/script extensions are rejected even without an allow-list, and common file types are checked with MIME detection when PHP's `fileinfo` support is available.
- CAPTCHA providers are configured on `/admin/settings?tab=protection`: Cloudflare Turnstile (`TURNSTILE_SECRET`, `TURNSTILE_SITE_KEY`), hCaptcha (`HCAPTCHA_SECRET`, `HCAPTCHA_SITE_KEY`), Google reCAPTCHA v2 (`RECAPTCHA_SECRET`, `RECAPTCHA_SITE_KEY`), and Friendly Captcha (`FRIENDLY_CAPTCHA_API_KEY`, `FRIENDLY_CAPTCHA_SITE_KEY`). Form snippets include the matching widget script when the selected provider has a site key.
- Admin 2FA uses TOTP secrets (`ADMIN_TOTP_SECRET` for the bootstrap user, optional TOTP secret for DB-backed users).
- `config/security.php` - global IP blocklist (exact IP addresses or IPv4 CIDR ranges).

## Protections

Admin sessions are bound to the authenticated account ID and credential fingerprint. Deleting/recreating an account or changing its password/TOTP credentials requires re-login; legacy sessions without identity metadata also require re-login after this update. Development bypass sessions are accepted only while the controller still permits the local development context.

Allowed origins/referer, honeypot field (`_website`), selectable CAPTCHA providers, per-form API key (generated with each new form and sent as a hidden field `_key`), rate limiting by IP+form with a configurable window, daily cap on submissions per form, global IP blocklist, simple case-insensitive spam filter by keywords/phrases.

To bound database growth, at most 200 blocked honeypot and keyword-spam submissions combined are stored per form per UTC calendar day. Further blocked requests still receive the usual success response, but are not stored. This limit is independent of the delivery quota.

**Reverse proxy:** By default, IP-based protections use `REMOTE_ADDR`. Behind Cloudflare/nginx, either set up `real_ip` at the web-server level or configure `trusted_proxies` in `config/security.php`. FormFlow only reads configured client IP headers when `REMOTE_ADDR` matches a trusted proxy entry. For `X-Forwarded-For`, it walks the chain from right to left until the first untrusted address. Include every trusted proxy in the chain, and configure the proxy to overwrite any single-address headers (such as `X-Real-IP` or `CF-Connecting-IP`) that you enable.


### Backup

Create a complete data archive outside the public web root:

```bash
php bin/formflow backup:create --output=/private/backups/formflow.tar
php bin/formflow backup:restore --input=/private/backups/formflow.tar --target=/empty/restore-directory
```

All CLI commands accept `--root=/application` to select the installation. HTTP requests and FormFlow CLI workers coordinate with backup creation using a shared filesystem lock in `storage/runtime/operations.lock`: existing operations finish first, and new operations wait while the archive is being created and verified. A request that cannot acquire the lock within 10 seconds returns HTTP 503 with `Retry-After`; a backup unable to acquire it within 60 seconds fails and can be retried. `/health` remains available. All application instances must share the same lock file on a filesystem that supports `flock`. Direct database or file edits, third-party scripts, and external services bypass this coordination and must be stopped separately during backup. The archive includes the database, uploads, configuration and environment credentials. Keep it private, restrict access and apply a retention policy; it is not encrypted.

Restore requires an empty target and validates the archive before extracting. The archive contains application data, not application code or dependencies: deploy the matching application version separately, place the restored data/configuration in that installation, and set ownership for the web/worker user before starting services. For Docker, restore persistent configuration and storage mounts as well as the environment file.

Regularly restore into an isolated empty directory and verify a known submission, its upload and the configuration before trusting a backup. Automated tests cover archive creation and restoration, including data/configuration round trips and unsafe archives. The admin SQLite download remains a database-only backup.

### Data retention / GDPR

Submissions can contain personal data. Recommended practices:

- don't store raw IP addresses - use a monthly-rotating hash (formflow already does this via `IP_HASH_SECRET`);
- define a retention period and delete submissions older than it;
- don't collect fields you don't need;
- restrict access to the SQLite file;
- use HTTPS;
- describe the processing in your privacy policy.

Example: delete records older than 180 days:

```bash
php bin/formflow retention:prune --days=180
```

## Alternatives

If you want a more feature-rich solution, consider:

### Self-hosted

- [FormLander](https://github.com/karloscodes/formlander) - Go backend, more features, but not PHP friendly and needs Docker for easier deployment.

### Hosted

- [Web3Forms](https://web3forms.com/) - hosted, free tier, more features.
- [Formspree](https://formspree.io/) - hosted, free tier, more features.

### Signup and submission counts

In **Admin → Analytics**, select a form and the last 7, 30, or 90 calendar days
(UTC), then apply the filters or choose **Export CSV**. The per-form table and CSV
include total submissions, accepted submissions (blocked spam/honeypot excluded),
unique emails, and sent notification emails.

Unique emails are deduplicated after trimming whitespace and lowercasing the
payload's `email` field. Missing or empty emails are excluded; repeated submissions
still count toward submission totals. Overall unique emails are deduplicated across
forms, so per-form unique counts need not sum to the overall count. Newsletter
counts represent signups, not verified or currently active subscriptions. Deleted
or expired submissions are not counted.

For server-to-server access, set `ANALYTICS_API_TOKEN` in `.env` to a random secret
(for example, generate one with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`).
An empty token disables access. This token can read aggregate counts for all forms;
keep it on your server and use HTTPS.

```sh
curl 'https://forms.example.com/api/analytics?form_id=newsletter&days=30' \
  -H "Authorization: Bearer $ANALYTICS_API_TOKEN"
```

Authorization, method and filters are checked before analytics storage is opened. A missing/unavailable database returns 503 and is not recreated by the endpoint.

The read-only GET endpoint returns `days`, `form_id`, and `analytics` containing
`summary`, `trend`, `statuses`, and `forms`. Summary counters include `total`,
`accepted`, `unique_emails`, `sent`, `failed`, `blocked`, and `delivery_rate`.
Omit `form_id` for all forms. Invalid filters return 422, missing/invalid tokens
return 401, and authenticated non-GET requests return 405. No individual email
addresses or submission payloads are returned.

## Development checks

```bash
composer install
vendor/bin/phpunit
composer analyse
```

PHPStan runs at level 6 with explicit collection and result types. The PHPUnit suite includes separate-process SQLite concurrency checks for overlapping workers, queue claims and abandoned-worker recovery, plus backup restoration, monitoring and webhook retry regressions. These tests exercise file-backed databases and process contention rather than only in-memory simulations.

To run the production Docker operations test locally:

```bash
docker build --load -t formflow-test .
python3 tests/Smoke/docker_operations.py --image=formflow-test
```

This test creates isolated named volumes, uses the null email transport, checks API authorization and queue health, restores a full backup, verifies restart persistence, and removes its temporary container and volumes. CI runs it after the PHP 8.4/8.5 test matrix passes.

## Automated public exports and Git synchronization

The optional publishing system from [issue #4](https://github.com/MrGKanev/FormFlow/issues/4)
supports **JSON, CSV, XML and JSONL** snapshots. Existing forms and submissions
remain private by default. Local exports need no external service. Git and an SSH
client are included in Docker and are required on the host only for Git sync.

1. Open a submission and set **Publication approval → Approved**. Legacy records
   start pending. **Mark reviewed** and email delivery never grant publication
   approval. Blocked spam is always excluded.
2. Open **Forms → Edit → Export & Synchronization** and explicitly select public
   payload fields. No fields are selected automatically. An empty allowlist
   cannot enable exports. Keep **Approved only** unless you deliberately want to
   publish pending and rejected submissions using **All submissions**.
3. Choose a format and matching relative filename, such as `catalog/entries.json`.
   Optionally add up to nine more files using `format | filename`, for example:

   ```text
   csv | downloads/entries.csv
   xml | feeds/entries.xml
   jsonl | downloads/entries.jsonl
   ```

4. Optionally enter an HTTPS/SSH Git URL, an **existing** branch and a target
   directory such as `data`. GitHub, GitLab, Gitea, Forgejo and generic HTTPS/SSH
   Git servers are supported. Initialize empty repositories with a first commit.
5. Save, preview, test the connection, then use **Export Now** or **Sync Now**.
   Actions use saved settings. Connection testing checks branch read access;
   synchronization checks write access. Preview shows at most 20 records in the
   selected primary format. Exports must be enabled for manual publishing.

Files are private at `storage/exports/<SHA-256 of form ID>/<filename>`, outside
`public/`. The page shows exact paths, per-file checksums/counts/sizes, last
export/sync, next attempt, job duration, failures and the last 100 operations.
Copy or mount **only generated files** when serving directly with Nginx/Apache.

Default JSON remains compatible with Phase 1:

```json
{"schema_version":"1.0","entries":[{"name":"Example Company","website":"https://example.com"}],"total_records":1}
```

### Mapping, filters and formats

Mapping uses `source | output_name`. Sources must be selected public fields and
output names must be unique. For example, `company | name` publishes the payload's
`company` as `name`. Removing a field from the allowlist also requires removing
any mapping/filter/sort reference to it. Save new fields before selecting them in
the sort dropdown.

Filter syntax is `field | operator | value`; all rules must match (AND). Only
selected fields may be filtered. Supported operators: `eq`, `ne`, `contains`,
`starts_with`, `gt`, `gte`, `lt`, `lte`, `empty`, `not_empty`. Text comparisons are
case-sensitive. Numeric comparisons require finite numbers; empty means null,
missing or an empty string, while zero and false are not empty. Examples:

```text
category | eq | Technology
rating | gte | 4
website | not_empty |
```

Choose inclusive UTC creation dates and ascending/descending order by database
submission ID or a selected payload field. SQLite sorts actual JSON numbers
numerically and text values lexically, with ID as the deterministic tiebreaker.
ID always means the database ID when used as the sort key; it is not added to the
published payload automatically.

Only selected top-level scalar payload values are exposed. Nested values,
including upload descriptors with private paths, become null. Choose whether
null/missing values remain null, become empty strings or are omitted; empty
strings can remain empty, become null or be omitted. Empty-to-null conversion
happens before the null policy. Database metadata, IP hashes, internal notes,
credentials and upload contents are never added. Explicitly selecting personal
fields such as email is a publication decision: those values become public.

JSON can be compact or pretty-printed. Disabling metadata produces a plain array.
JSONL writes one object per line, followed by an optional `_metadata` footer.
XML uses `<export><entries><entry><field name="..." type="...">...</field>` and
optional metadata; null fields have `null="true"`. XML characters are escaped and
invalid XML control characters removed. CSV has a fixed mapped header, correctly
quotes delimiters/newlines, serializes booleans as true/false, and neutralizes
spreadsheet formulas. Null/missing/omitted cells are empty. CSV has no metadata
rows; JSON/XML/JSONL support schema version, record count and an optional export
timestamp. The timestamp is excluded from content change detection.

All files use the same filtered snapshot, streamed through a private spool rather
than loaded into memory. Each file is replaced atomically. A failed operation
preserves valid local exports and never modifies/deletes source submissions.
Output paths are confined to the form directory; symlinks, traversal, hidden
paths and overlapping filenames are rejected. Unchanged content does not rewrite
files or create another Git commit. All configured generated files are committed
together, while application/database/configuration files are never staged.

### Scheduling, events and recovery

The Docker worker checks every minute. On a regular installation, run cron as the
application user so shared locks and exports remain writable:

```cron
* * * * * cd /path/to/FormFlow && php bin/formflow exports:work
```

Select automatic triggers: **Scheduled interval**, submission creation, approval
changes, payload updates, deletion (including retention), or authenticated
webhooks. No selected triggers means manual-only publishing. After an initial
snapshot/configuration change, event-only forms run when a selected event changes
their revision. SQLite triggers capture mutations, including direct payload
updates and retention deletions, without network work inside submission requests.
Changes during a job remain pending for the next run. Email retries and reviewing
notes do not trigger publication.

The interval (5–10080 minutes, default 15) also limits event-triggered jobs.
Debounce waits 0–3600 seconds after the last submission change before processing
pending events. Repeated changes/webhooks coalesce into one per-form revision row.
Per-form locks prevent overlapping HTTP and worker jobs. Manual runs bypass the
interval/debounce. A manual local export keeps Git sync pending for the worker.

Failures retry after 2, 4, 8, … minutes, capped at 24 hours; manual retry is
immediate. Generic errors identify the local export or Git stage without logging
secret-bearing exception/remote output. The last successful export/sync remains
visible. A successful job resets the failure count and starts the next interval.
The worker continues other forms after failure and exits nonzero if any job fails.

```sh
php bin/formflow exports:run --form=directory
php bin/formflow exports:run --form=directory --sync
php bin/formflow exports:work
php bin/formflow exports:status --form=directory
```

All commands accept `--root=/path/to/FormFlow`. Status returns one JSON object per
form with file/job history and the export worker heartbeat; it contains no payload
or credentials. Omit `--form` for all forms. Missing databases are never recreated
by these commands or the webhook endpoint.

For webhook triggers, set a private server environment variable such as
`FORMFLOW_EXPORT_WEBHOOK_DIRECTORY`, enter its **name** in the form, and enable
the webhook trigger. Calls only enqueue a revision; the worker applies the same
interval/debounce rules:

```sh
curl -X POST 'https://forms.example.com/api/exports/directory/trigger' \
  -H "Authorization: Bearer $FORMFLOW_EXPORT_WEBHOOK_DIRECTORY"
```

The endpoint returns 202 when queued, 401 for a wrong/missing token or disabled
form, 405 for non-POST requests, and 503 for unavailable storage. The body is
ignored, no submission data is returned, and responses use `Cache-Control:
no-store`. Use a separate scoped secret for each form and HTTPS.

### Git authentication and Docker

Never put a token/password in a repository URL or form settings. For HTTPS,
configure a server variable such as `FORMFLOW_GIT_TOKEN_DIRECTORY`, then enter
**that variable's name** in the form. Set the HTTPS username required by the Git
provider: for example `oauth2` for GitLab, `x-access-token` for GitHub, or your
account username for Gitea/Forgejo. A private askpass helper passes credentials
through environment variables, never command arguments or commit data. Use a
repository-scoped write token and protect `.env` like SMTP credentials. HTTP and
CLI both load `.env`; a private Compose override can also supply variables to
both services.

SSH uses server-managed deploy keys and trusted host keys with noninteractive
strict verification. `FORMFLOW_GIT_SSH_COMMAND` is an operator setting (never an
admin form field) for selecting keys/known_hosts. After preparing a directory
readable by container user `www-data`, use a Compose override:

```yaml
services:
  formflow:
    volumes:
      - /private/formflow-git:/run/formflow-git:ro
    environment:
      FORMFLOW_GIT_SSH_COMMAND: "ssh -i /run/formflow-git/id_ed25519 -oIdentitiesOnly=yes -oBatchMode=yes -oStrictHostKeyChecking=yes -oUserKnownHostsFile=/run/formflow-git/known_hosts"
  worker:
    volumes:
      - /private/formflow-git:/run/formflow-git:ro
    environment:
      FORMFLOW_GIT_SSH_COMMAND: "ssh -i /run/formflow-git/id_ed25519 -oIdentitiesOnly=yes -oBatchMode=yes -oStrictHostKeyChecking=yes -oUserKnownHostsFile=/run/formflow-git/known_hosts"
```

Existing writable storage mounts hold exports and isolated Git checkouts; the
application filesystem can remain read-only. Git disables hooks, never force
pushes, and stages only generated paths. A rejected push is rebuilt from the
latest remote head on retry. Each network command times out after 60 seconds.
Check filesystem access, repository/branch permissions, SSH host keys and network
connectivity when troubleshooting. Export/runtime/Git files are excluded from Git
and Docker build contexts and are rebuildable, outside FormFlow backups.

### Static deployment and deletion limits

A static site reads its own deployed data, with no request to FormFlow:

```js
const { entries } = await fetch('/data/entries.json').then(response => response.json());
```

Commit the site's HTML/assets independently. Cloudflare Pages, GitHub Pages,
Netlify, Vercel and self-hosted web servers can serve these files alongside the
site. Deployed data remains accessible when FormFlow is offline. Set an interval
appropriate for hosting deployment quotas.

Deletion/rejection updates future snapshots when using approved-only exports.
With **All submissions**, rejection does not hide the record; delete it or switch
to approved-only. Git history, files under old filenames, backups, CDN caches and
previous deployments can retain copies. Disabling a form/destination does not
retract existing published files. GDPR erasure can require rewriting Git history,
removing old output paths, purging deployments/caches and applying backup retention
separately. Do not publish information whose deletion requirements cannot be met.

### Additional repositories and direct delivery (Phase 3)

**Additional delivery destinations** supports up to ten enabled targets alongside
an optional primary Git repository. Expand the relevant section, enable it, fill
in its settings, then save. Each save provides a blank row of each type for adding
another target. Every target receives exactly the same selected export files.

Each target keeps its own acknowledgement and last attempt/success/error. A failed
target retries without republishing unchanged files to successful S3, SFTP or
Cloudflare targets. Git always checks its remote branch and avoids empty commits.
The overall last successful synchronization advances only when all targets finish.
No external delivery happens during **Export Now**; use **Sync Now** or the worker.
Disabling a target does not remove its existing objects/files/deployments.

Credentials and SSH file paths for these targets reference server variables
starting with `FORMFLOW_EXPORT_`, for example:

```dotenv
FORMFLOW_EXPORT_S3_ACCESS=example-access-key
FORMFLOW_EXPORT_S3_SECRET=replace-with-private-secret
FORMFLOW_EXPORT_SFTP_KEY=/run/formflow-git/id_ed25519
FORMFLOW_EXPORT_SFTP_HOSTS=/run/formflow-git/known_hosts
FORMFLOW_EXPORT_CLOUDFLARE_TOKEN=replace-with-private-token
```

Store real values privately in `.env` or in both container services' environment;
enter only variable **names** in the UI. Do not copy these example secrets into
production. Authentication values never enter exported files, version manifests,
status output or error history. Additional Git targets use the existing
`FORMFLOW_GIT_TOKEN_` prefix and the same SSH operator configuration as primary Git.

- **Git:** select another URL, branch, directory and credential reference. Each
  repository has an isolated checkout; each commit contains only generated paths.
- **S3-compatible storage:** enter an HTTPS endpoint **origin**, bucket, region,
  optional object prefix and access/secret-key variable names. An optional session
  token variable supports temporary credentials. Uploads use path-style URLs,
  streaming PUT and native [cURL AWS SigV4](https://curl.se/libcurl/c/CURLOPT_AWS_SIGV4.html)
  signing with a SHA-256 payload hash. This supports AWS S3, R2 (`auto` region),
  MinIO and other compatible HTTPS endpoints. Configure bucket read access/CDN
  serving separately; FormFlow never changes bucket ACLs. Use bucket/prefix-scoped
  credentials and an existing bucket. Redirects are disabled and TLS is verified.
- **SFTP:** enter hostname, port, SSH username, absolute target directory and the
  variable names holding the private key and known_hosts **paths**. OpenSSH's
  `sftp` client must be installed (included in Docker), with a noninteractive key
  or agent. Strict host verification is mandatory. The client creates missing
  directories, uploads to a temporary remote name, sets the public file to 0644,
  then renames it over the previous file. The server must support atomic overwrite
  rename. Interrupted transfers can leave temporary `.formflow-...` remote files
  for the operator to remove; the previous final file remains intact until rename.
- **Cloudflare Pages:** enter account ID, dedicated project, branch, asset prefix
  and API-token variable. Confirm the project contains **only FormFlow data**:
  [Direct Upload deployments](https://developers.cloudflare.com/api/pages/deployments/methods/create/)
  replace the whole deployment and do not merge an existing site's assets.
  Create a dedicated Direct Upload Pages project with the chosen production branch
  first and grant the token Pages Write access to its account. FormFlow obtains a
  temporary upload JWT, checks missing asset hashes, uploads only missing export
  assets, registers hashes, then deploys the complete manifest. Public CORS and
  `nosniff` headers let another static site fetch this data. No database, HTML,
  private files or application configuration is uploaded. Assets are limited to
  **8 MiB each** to bound PHP base64 memory. API acceptance is recorded as sync
  success; Cloudflare completes deployment asynchronously. Real provider account
  permissions and quotas still apply.

S3 and SFTP replace individual files; a multi-file delivery is not one atomic
remote transaction. All local files come from one snapshot and are individually
atomic. Existing remote copies remain readable if another target fails, while
scheduled retries bring targets up to date. Sync status records request acceptance,
not an independent read-back check of remote storage.

### Cron schedules, versions and resource monitoring

An optional **Custom cron schedule** uses five numeric fields in UTC:
`minute hour day-of-month month weekday`. Lists, ranges, wildcards and steps are
supported; Sunday is 0 or 7. Examples: `*/15 * * * *`, `0 */3 * * *`,
`0 2 * * 1-5`. Day-of-month and weekday use OR when both are restricted. Names,
year fields and timezone modifiers are rejected. Impossible dates are rejected;
leap-day schedules work across century boundaries.

Enable **Scheduled interval** for cron runs. The interval remains the minimum
spacing between automatic jobs, and event triggers can run before the next cron
occurrence once the interval/debounce permits them. Missed cron occurrences
coalesce into the next worker attempt rather than replaying many deployments.
Retries follow backoff even if the next cron occurrence is later. Manual-only
forms do not run automatically.

Set **Retained export versions** to 1–100 to keep immutable, content-addressed
local copies. Zero disables creating/pruning new versions. The current content
and up to the configured total number of recent distinct versions are retained;
unchanged snapshots reuse the same version. Manifests are published only after
all version files are copied, and contain timestamps and checksums, never secrets.
They are private at:

```text
storage/export-versions/<SHA-256 of form ID>/<version ID>/manifest.json
storage/export-versions/<SHA-256 of form ID>/<version ID>/files/<filename>
```

The admin page and `exports:status` list retained versions. Inspect or copy files
from these paths as the application user; restoring a version is not an edit to
the original submissions, and subsequent synchronization regenerates data from
the current database. Version copies are excluded from Git, Docker build contexts
and FormFlow's standard backup. Back them up privately if historical snapshots
must survive a host failure. **Deleting a submission does not erase retained
versions**; include them in your GDPR/retention process.

Monitoring includes per-file count/size/checksum, per-target status, worker
heartbeat, elapsed job time and PHP **process peak memory** (including earlier
jobs in the same process). History keeps the last 100 operations with record
counts, total output bytes, duration and peak memory. CLI status returns these
same fields without submission payloads or credentials.

Publishing continues to use full snapshots so updates, rejections and deletions
are reflected correctly. Incremental/delta exports are not included.
