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

`GET /health` is public and unauthenticated. With `Accept: application/json` (or `?format=json`) it returns
`status` (`ok`/`degraded`), `database.status` (`ok`, `unavailable`, `not_initialized`), `mail_queue` and
`webhook_queue` (`pending`, `oldest_pending_age_seconds`; mail also `failed`) and `backup`
(`last_success_at`, `verification` of `ok`/`failed`/`unknown`, `verified_at`). It answers 503 only when the
database cannot be read; queue age and backup state are informational, use `delivery:check` or
`/api/delivery-status` to alert on them. It never contains recipients, paths, error text or secrets.

## Backup

```bash
php bin/formflow backup:create --output=/private/backups/formflow.tar
php bin/formflow backup:restore --input=/private/backups/formflow.tar --target=/empty/dir
```

Verify the newest backup (restores it into a scratch directory, runs `PRAGMA integrity_check`,
compares every table's row count with the counts recorded in the archive manifest, and records the result
in `storage/runtime/backup-verification.json`; exit 1 on failure):

```bash
php bin/formflow backup:verify --directory=/private/backups [--notify]
```

`--notify` emails `DELIVERY_ALERT_EMAIL` on failure (once per hour while unchanged, plus one recovery
message), like `delivery:check`. Run it from cron, e.g. daily after the backup. Archives made before this
feature have no recorded counts: integrity is still checked, counts are not compared.

Contains database, uploads, config **and credentials** — unencrypted, keep private. Requests wait
(up to 10 s, then 503) while a backup holds the lock `storage/runtime/operations.lock`.
Code and GeoLite data are not included. Test restores regularly. Exports and export versions are
rebuildable and not included.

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
