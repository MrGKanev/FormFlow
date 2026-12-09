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

The optional first phase of [issue #4](https://github.com/MrGKanev/FormFlow/issues/4)
publishes full JSON snapshots of **approved submissions only**. Existing forms
and submissions remain private by default. It requires PHP as usual; Git and an
SSH client are needed only for Git synchronization (both are in the Docker image).
There are no provider API calls or paid services.

1. Open a submission and set **Publication approval → Approved**. Pending and
   rejected submissions, including legacy submissions, are excluded. **Mark
   reviewed** and email delivery status do not grant publication approval. Blocked
   spam submissions remain excluded even if approved.
2. Open **Forms → Edit → Export & Synchronization**. Select the payload fields
   that are safe to publish, one per line or comma-separated. No fields are
   selected automatically. An empty allowlist cannot enable exports.
3. Set a relative JSON filename, such as `entries.json` or `catalog/entries.json`,
   and enable exports. Choose an interval from 5 to 10080 minutes (15 by default).
4. Optionally enter an HTTPS or SSH Git repository URL, an **existing** branch,
   and a target directory, such as `data`. This works with GitHub, GitLab, Gitea,
   Forgejo and other HTTPS/SSH Git servers. Initialize an empty repository with a
   first commit before using it. Save settings, preview the selected fields, test
   the connection, then use **Export Now** or **Sync Now**.

Actions use saved settings. **Export Now** writes locally; **Sync Now** writes
locally and pushes if a repository is configured. Both require exports to be
enabled. Preview shows at most 20 approved records and never writes an export.
Connection testing verifies branch read access; actual synchronization verifies
write access. Commit messages support `{form_id}`, `{count}`, and `{date}` (UTC).

Local output is private at
`storage/exports/<SHA-256 of form ID>/<filename>`. The exact path, count, byte size,
last export/sync, next attempt, consecutive failures and last 20 operations are
shown in the administration page. The export directory is outside `public/`; copy
or mount **only the generated file** if serving it directly with Nginx or Apache.
The output looks like:

```json
{"schema_version":"1.0","entries":[{"name":"Example Company","website":"https://example.com"}],"total_records":1}
```

Only selected top-level scalar payload values are included. Missing values and
nested values (including upload descriptors with private paths) become JSON null;
empty strings stay empty strings. Database columns, IP hashes, internal notes,
credentials and upload contents are never added. Records are ordered by submission
ID. New approvals, updated payloads, rejection and deletion are reflected in the
next full snapshot. Optional field selection must be reviewed as a publication
decision: selecting an email or other personal field deliberately makes it public.

### Scheduling and recovery

The Docker worker checks exports every minute. On a regular installation, run
cron as the application user so exports and shared lock files remain writable:

```cron
* * * * * cd /path/to/FormFlow && php bin/formflow exports:work
```

Each form uses its own configured interval, grouping changes into one snapshot.
Manual commands:

```sh
php bin/formflow exports:run --form=directory
php bin/formflow exports:run --form=directory --sync
php bin/formflow exports:work
```

Commands also accept `--root=/path/to/FormFlow`. Disabled forms do nothing. The
worker continues other forms after a failed job and exits nonzero if any job
fails. Per-form locks prevent overlap between HTTP actions and workers. A failed
job retries automatically after exponential delays of 2, 4, 8, … minutes, capped
at 24 hours; a manual run can retry immediately. The next normal interval begins
after a successful run. No retry loop runs inside submission requests.

Snapshots stream to a temporary file and replace the previous file atomically.
SHA-256 checksums detect actual file changes; there is no volatile timestamp in
the published content. Unchanged data does not rewrite the local file or create
another Git commit. Git uses a dedicated checkout under `storage/export-git/`,
stages and commits only the generated path, disables hooks, and never force pushes.
A rejected push leaves the valid local snapshot and original database intact;
the next attempt fetches the latest remote branch and rebuilds the commit. Network
commands time out after 60 seconds each. Error history contains generic errors,
not remote command output that might expose credentials. Check filesystem access,
Git server permissions, branch existence, host keys and network access when a job
fails. Export data and private runtime/Git working files are excluded from Git and
Docker build contexts; they are rebuildable and are not part of FormFlow backups.

### Authentication and Docker

Never put a token/password in the repository URL or in form settings. For HTTPS,
configure a server environment variable such as `FORMFLOW_GIT_TOKEN_DIRECTORY`,
then enter **that variable's name** in the form. Set the HTTPS Git username to
the value required by the provider: for example, `oauth2` for GitLab,
`x-access-token` for GitHub, or your account username for Gitea/Forgejo.
Git receives the token through a
private askpass helper and environment, never command arguments or commit data.
Use a token scoped to writing the target repository. `.env` is loaded by HTTP and
CLI commands; protect it like the existing SMTP credentials. Tokens can also be
provided directly to both container services through a private Compose override.

For SSH, install a restricted deploy key and trusted `known_hosts` file readable
by the worker/web user. Host verification is strict and authentication is
noninteractive. A server-managed `FORMFLOW_GIT_SSH_COMMAND` can select an identity
and host-key file; it is an operator setting, never an administrator form field.
For example, after preparing `/private/formflow-git` with suitable permissions for
container user `www-data`, use a Compose override:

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

The existing writable storage mount holds snapshots and isolated Git checkouts;
the application filesystem can remain read-only. No application database,
configuration or credentials are copied to the target repository. Do not mount
the entire FormFlow storage directory into a public website.

### Static deployment and deletion limits

With target directory `data` and filename `entries.json`, a static site reads the
file from its own deployment:

```js
const { entries } = await fetch('/data/entries.json').then(response => response.json());
```

Commit the static site's HTML/assets independently. Cloudflare Pages, GitHub
Pages, Netlify, Vercel or a self-hosted web server can serve this JSON alongside
the site; visitors never call FormFlow. The deployed snapshot stays available
while FormFlow is offline. Set an appropriate sync interval for hosting quotas.

Deletion or rejection removes records from **future snapshots only**. Earlier
Git commits, local files under old filenames, backups, CDN caches and previous
hosting deployments may retain copies. Disabling exports does not retract already
published files. A GDPR erasure request can require rewriting Git history,
removing old output paths, purging deployments/caches and applying backup retention
separately. Do not publish information whose deletion requirements cannot be met
by this workflow.

This phase intentionally uses JSON, one destination per form, full snapshots and
interval scheduling. CSV/XML/JSONL, field renaming, arbitrary filters, incremental
exports, event/webhook triggers, cron expressions and direct hosting/S3/SFTP
integrations from the later proposed phases are not implemented.
