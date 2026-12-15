# Operations

## Queues and workers

```dotenv
MAIL_DELIVERY_MODE=queue
WEBHOOK_DELIVERY_MODE=queue
```

```cron
* * * * * cd /var/www/formflow && php bin/formflow mail:work --limit=100
* * * * * cd /var/www/formflow && php bin/formflow webhooks:retry --limit=100
* * * * * cd /var/www/formflow && php bin/formflow exports:work
15 3 * * * cd /var/www/formflow && php bin/formflow retention:prune --days=180
```

(The Docker `worker` does this for you.) Also: `mail:retry-failed --limit=N`.

- **Mail:** up to `MAIL_MAX_ATTEMPTS` (5), exponential jittered backoff
  (`MAIL_RETRY_BASE_DELAY_SECONDS` 60, `MAIL_RETRY_MAX_DELAY_SECONDS` 3600). Exhausted or invalid
  deliveries stay failed until **Resend** / `mail:retry-failed`. At-least-once delivery.
- **Webhooks:** 3 attempts in queue mode (2 in sync mode); retries on network errors, 408/429, 5xx,
  honouring `Retry-After` (max 24 h). Each carries `X-FormFlow-Delivery-ID`, stable across retries —
  receivers should deduplicate. Redirects are not followed.

## Monitoring

```bash
php bin/formflow delivery:status    # JSON; exit 1 when unhealthy
php bin/formflow delivery:check [--notify]
```

Thresholds: `DELIVERY_QUEUE_MAX_AGE_SECONDS` (900), `DELIVERY_WORKER_MAX_AGE_SECONDS` (900),
`DELIVERY_FAILED_THRESHOLD` (1). Email alerts need SMTP + `DELIVERY_ALERT_EMAIL`.
External checks: `GET /api/delivery-status` with `Authorization: Bearer $OPERATIONS_API_TOKEN` (503 when unhealthy).

`GET /health` is public and unauthenticated. Each installation decides in **Admin -> Settings -> Maintenance -> Health endpoint**
whether it exists (`HEALTH_ENABLED`, default on; when off it answers 404) and which JSON sections it shows
(`HEALTH_SECTIONS`, comma list of `database`, `mail_queue`, `webhook_queue`, `backup`; default all). Hidden sections
never hide a failure: `status` and the 503 code still report an unreadable database. The Docker health check treats 404
as alive, so disabling the endpoint does not mark the container unhealthy. With `Accept: application/json` (or `?format=json`) it returns
`status` (`ok`/`degraded`), `database.status` (`ok`, `unavailable`, `not_initialized`), `mail_queue` and
`webhook_queue` (`pending`, `oldest_pending_age_seconds`; mail also `failed`) and `backup`
(`last_success_at`, `verification` of `ok`/`failed`/`unknown`, `verified_at`). It answers 503 only when the
database cannot be read; queue age and backup state are informational, use `delivery:check` or
`/api/delivery-status` to alert on them. It never contains recipients, paths, error text or secrets.

## Backups

Commands (all in `bin/formflow`; running it with an unknown command prints the usage list):

```bash
php bin/formflow backup:create --output=/private/backups/formflow.tar
php bin/formflow backup:scheduled --directory=/private/backups
php bin/formflow backup:restore --input=/private/backups/formflow.tar --target=/empty/dir
```

The admin Settings page also has **Backup -> Download database** (`POST /admin/backup`), which
downloads the SQLite database only, not a full archive.

`BackupService::create` writes a tar archive (mode 0600; the destination must not already exist) containing:

- a consistent snapshot of the database taken with `VACUUM INTO` (read-only connection, safe while the app runs),
- `config/`, `storage/uploads/` and `.env`,
- `manifest.json` with size and SHA-256 per file.

It refuses symlinked `config` or `storage/uploads` directories and links pointing outside the project, and fails
if a stored submission references an upload that is missing from the archive. Archives contain credentials and are
not encrypted: keep them private. Code, GeoLite data, exports (`storage/exports`), export checkouts and retained
export versions are not included (exports are rebuildable).

`backup:scheduled` (`ScheduledBackup`) creates `formflow-<UTC date>-<random>.tar` in `--directory`, restores it
into a private scratch directory and verifies it before publishing it. It makes at most one backup per 24 h (fixed in
`ScheduledBackup::run`; calling it more often is a no-op). Unfinished `.formflow-incomplete-*.tar` files are
removed on the next run. The Docker `worker` calls it in its loop unless `FORMFLOW_AUTO_BACKUP=0`, writing to
`/var/backups/formflow` (the `formflow-backups` volume); copy these off the host. Old archives are not pruned.

`backup:create` and `backup:scheduled` take the exclusive lock `storage/runtime/operations.lock`; every other CLI
command and web request holds it shared, so requests wait (up to 10 s, then 503) during a backup and a backup waits up to 60 s
for running workers.

### Restore

```bash
php bin/formflow backup:restore --input=/private/backups/formflow.tar --target=/srv/formflow-restored
```

The target must be a new or empty directory, not a symlink. The command validates every archive path, checks each
file against the manifest checksums, rejects unlisted entries and symlinks, extracts with mode 0600, rewrites
`DATABASE_PATH` in the restored `.env` when needed, and runs `PRAGMA integrity_check`. On any error the target is emptied again.
It restores data only: deploy the application code into that directory (or copy the restored `config/`, `storage/`
and `.env` into an existing install), then start the app. Schema upgrades run automatically on first use
([database.md](database.md#how-migrations-run)). Test restores regularly.

### Verify

Verify the newest backup (restores it into a scratch directory, runs `PRAGMA integrity_check`,
compares every table's row count with the counts recorded in the archive manifest, and records the result
in `storage/runtime/backup-verification.json`; exit 1 on failure):

```bash
php bin/formflow backup:verify --directory=/private/backups [--notify]
```

`--notify` emails `DELIVERY_ALERT_EMAIL` on failure (once per hour while unchanged, plus one recovery
message), like `delivery:check`. Run it from cron, e.g. daily after the backup. Archives made before this
feature have no recorded counts: integrity is still checked, counts are not compared.

## Retention / GDPR

Raw IPs are never stored (rotating hash via `IP_HASH_SECRET`). Collect only needed fields, use HTTPS,
restrict the SQLite file, and prune: `php bin/formflow retention:prune --days=180`.

## Analytics API

Admin → Analytics shows totals, accepted, unique emails (trimmed, lowercased) and sent mail per form.
Signups are not verified subscriptions. Server access:

```bash
curl 'https://forms.example.com/api/analytics?form_id=newsletter&days=30' \
  -H "Authorization: Bearer $ANALYTICS_API_TOKEN"
```

Read-only GET, aggregates only. 401 bad token, 422 bad filters, 503 no database; empty token disables it.

## Export destinations

Configuration and field semantics are in [exports.md](exports.md); this section is the operator view.
Destination types accepted by the code (`ExportDestinationConfig`): `git`, `s3`, `sftp`, `cloudflare`.
A **webhook** is not a destination: it is an inbound trigger (`POST /api/exports/<form>/trigger`, 202/401/405/503) that only queues an export run.

Delivery happens only on a sync run (`exports:run --form=ID --sync`, the worker, or "Sync Now"). Each target keeps its own
status in `storage/runtime/exports/<sha256 of form id>/state.json`; a failed target does not cause already-successful targets to be re-sent.

- **Git:** needs `git` on the host. The checkout is kept in `storage/export-git/<hash>`; the branch must already exist.
  HTTPS uses a token from the environment variable named in the form (`FORMFLOW_GIT_TOKEN_*`); SSH uses
  `FORMFLOW_GIT_SSH_COMMAND` (default `ssh -oBatchMode=yes -oStrictHostKeyChecking=yes`). Hooks are disabled and there is no force-push.
- **SFTP:** needs the `sftp` client; key and known_hosts paths come from environment variables named per target (for example
  `FORMFLOW_EXPORT_SFTP_KEY`, `FORMFLOW_EXPORT_SFTP_HOSTS`), strict host-key checking, batch mode. Upload is to a temporary name followed by rename.
- Use "Test connection" in the form editor before syncing; for Git it only checks that the branch is readable.

## Export symlink rule

All private export paths go through `src/ExportFiles.php`. Symlinks are only checked **below the application root**:

- The root itself and everything above it (a deployment `current` symlink, `/var` on macOS) are trusted and may be symlinks.
- Every component created or traversed beneath the root (`storage`, `storage/exports`, `storage/runtime`, the per-form
  hash directory, sub-directories of a filename) must **not** be a symlink; otherwise the run fails with "Symlinks are not allowed in export paths."
- The final export file must not be a symlink or a non-regular file ("Invalid export file path.").
- `..` segments and paths outside the root are rejected.

Consequence: do not replace `storage/` or `storage/exports` with a symlink to another volume; mount a volume at the
directory instead, or symlink the whole deployment root.

## Troubleshooting

| Symptom | Check |
|---|---|
| `Application is busy with another operation.` / HTTP 503 | A backup holds `storage/runtime/operations.lock`; wait, or look for a stuck `backup:create` process. |
| Mail stays `pending_mail` | `MAIL_DELIVERY_MODE=queue` needs `mail:work` to run (cron or the Docker worker); check `delivery:status`. |
| Mail `failed` and not retrying | Attempts reached `MAIL_MAX_ATTEMPTS`; fix SMTP, then run `mail:retry-failed` or use **Resend**. |
| `delivery:check` exits 1 | See the `alerts` list in its JSON output (old queue entry, stale worker heartbeat, failed deliveries over threshold). |
| `Submission database is unavailable.` | `DATABASE_PATH` is wrong or the file does not exist; these commands never create it. |
| `Export failed for form <id>.` on stderr | Details are hidden on purpose; read `exports:status --form=<id>` (`error`, per-target `error`) and check permissions, the symlink rule and credentials. |
| `Symlinks are not allowed in export paths.` | See the symlink rule above. |
| Export is missing records | Only approved submissions matching the form's filters are exported; check **Publication approval**. |
| `backup:create` says the destination exists | Choose a new `--output`; it never overwrites. |
| `Restore target must be empty.` | Use a new, empty directory for `--target`. |
| `Backup checksum mismatch` on restore | The archive is corrupt or modified; use another copy. |
| `--limit must be a positive integer.` | `--limit` and `--days` accept integers of 1 or more. |
