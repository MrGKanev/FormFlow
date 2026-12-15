# Public exports and Git sync

Optional publishing of selected submission data as static files ([issue #4](https://github.com/MrGKanev/FormFlow/issues/4)).
Everything is private and off by default; local exports need no external service. Git and an SSH
client are included in Docker (needed on the host only for Git/SFTP).

## Quick setup

1. Set **Publication approval → Approved** on a submission (legacy records start pending; blocked spam is never exported).
2. **Forms → Edit → Export & Synchronization**: list the public fields (none by default; an empty list cannot enable exports),
   pick a format and a relative filename (e.g. `catalog/entries.json`). Extra outputs: `format | filename`, up to 9.
3. Optionally add a Git URL (HTTPS/SSH), an **existing** branch and a directory.
4. Save → preview (20 records) → **Test connection** → **Export Now** / **Sync Now**.

Files are written to `storage/exports/<sha256 of form id>/<filename>`, outside `public/`.
Export Now is local only; delivery happens on Sync Now or the worker.

Default JSON: `{"schema_version":"1.0","entries":[{...}],"total_records":1}`. Static sites fetch it directly
(`fetch('/data/entries.json')`), so they keep working when FormFlow is offline.

## Content

- **Mapping:** `source | output_name` (unique names, selected fields only).
- **Filters** (AND): `field | operator | value` with `eq ne contains starts_with gt gte lt lte empty not_empty`
  (text is case-sensitive; numeric needs finite numbers).
- **Sort:** database ID or a selected field; ID is the tiebreaker. Optional inclusive UTC date range.
- **Values:** only top-level scalars; nested values/uploads become null. Null/empty handling is configurable.
  Metadata, IP hashes, notes, credentials and uploads are never added. Selecting e.g. `email` publishes it.
- **Formats:** JSON (pretty/compact, optional metadata), JSONL (optional `_metadata` footer), XML (escaped),
  CSV (fixed header, formula-safe, no metadata).
- **Safety:** one filtered snapshot per job, atomic per-file replace, paths confined to the form directory,
  failed runs keep the last good export. Unchanged content (SHA-256, timestamp excluded) is not rewritten or committed.

## Full vs incremental mode

- **Full** (default): each file is the complete current snapshot, so updates, rejections and deletions are reflected.
- **Incremental**: the configured files contain only changes since the last delivery. Each row has
  `_operation` (`reset`, `upsert`, `delete`), `_id`, `_cursor` and `_base_cursor` before the mapped fields;
  consumers apply rows only when `_base_cursor` matches their last cursor, and a `reset` row means "start over".
  A companion `<name>.snapshot.<ext>` file always holds the full current state for recovery
  (the name must not collide with other outputs). The delta is acknowledged only after every target succeeds;
  a failed or superseded delivery is re-sent as a reset. Changing the config also resets. A private
  checkpoint (`incremental.sqlite` under `storage/runtime`) holds public projections only.
  Unchanged data keeps the last delta byte-identical, so no extra commit is made.

## Triggers and scheduling

Triggers: scheduled interval, submission created/approval changed/payload updated/deleted (incl. retention),
or webhook. None selected = manual only. Events only enqueue a revision; the worker applies the rules:

- Interval 5–10080 min (default 15) also rate-limits event jobs; debounce 0–3600 s; changes coalesce.
- Optional **cron** (UTC, 5 numeric fields, e.g. `0 */3 * * *`); missed runs coalesce into one.
- Per-form locks prevent overlap; manual runs bypass interval/debounce.
- Failures retry after 2, 4, 8 … min (max 24 h); the last successful export stays visible.

```sh
php bin/formflow exports:run --form=directory [--sync]
php bin/formflow exports:work          # cron: * * * * *
php bin/formflow exports:status [--form=directory]   # JSON, no payloads or secrets
```

Webhook trigger: put a secret in a server variable (e.g. `FORMFLOW_EXPORT_WEBHOOK_DIRECTORY`), enter its **name** in the form, then

```sh
curl -X POST https://forms.example.com/api/exports/directory/trigger \
  -H "Authorization: Bearer $FORMFLOW_EXPORT_WEBHOOK_DIRECTORY"   # 202 queued, 401, 405, 503
```

## Destinations

Up to ten enabled targets next to the primary Git repo, all receiving the same files, each with its own
status and retry (successful targets are not re-sent). Credentials are **variable names** referencing
server environment (`.env` or both containers); never secrets in forms, URLs or exports.

```dotenv
FORMFLOW_EXPORT_S3_ACCESS=...   FORMFLOW_EXPORT_S3_SECRET=...
FORMFLOW_EXPORT_SFTP_KEY=/run/formflow-git/id_ed25519   FORMFLOW_EXPORT_SFTP_HOSTS=/run/formflow-git/known_hosts
FORMFLOW_EXPORT_CLOUDFLARE_TOKEN=...   FORMFLOW_GIT_TOKEN_DIRECTORY=...
```

- **Git** (GitHub, GitLab, Gitea, Forgejo, generic): HTTPS token in `FORMFLOW_GIT_TOKEN_*` plus the provider's
  username (`x-access-token` GitHub, `oauth2` GitLab). SSH uses operator-set `FORMFLOW_GIT_SSH_COMMAND` with a
  read-only key mount and strict host checking. Hooks disabled, no force-push, only generated paths staged,
  rejected pushes rebuilt from the remote head, 60 s timeout per command.
- **S3-compatible** (AWS, R2, MinIO): HTTPS endpoint origin, bucket, region, optional prefix, access/secret
  (and session token) variable names; requests are signed with AWS Signature V4 in PHP (no libcurl signing support or SDK needed), TLS verified, no redirects; bucket must exist. The admin export page's connection test sends a signed `HEAD` on the bucket.
- **SFTP:** host, port, user, absolute directory, key and known_hosts path variables; strict host checking;
  temp upload then rename (leftover `.formflow-*` files may need manual cleanup).
- **Cloudflare Pages:** account ID, **dedicated** Direct Upload project, branch, token variable. Direct Upload replaces
  the whole deployment, so the project must contain only FormFlow data. Assets up to 25 MiB, streamed; CORS and `nosniff` headers added.
  Sync success means the API accepted the deployment.

Multi-file delivery is not one atomic remote transaction; status records acceptance, not a read-back.

## Static hosting examples

Point the site at the repository (or target) that FormFlow publishes into; every push/deploy updates the data.

- **GitHub Pages / GitLab Pages / Gitea:** sync into the site repo (`data/` directory); the host publishes on push.
- **Netlify / Vercel / Cloudflare Pages (Git-connected):** same repo sync; the host rebuilds on push.
  Mind free-tier build quotas: use a longer interval or cron (e.g. hourly) and debounce.
- **Cloudflare Pages (direct):** use the Cloudflare destination with a dedicated project, no Git needed.
- **Nginx/Apache:** use S3/SFTP delivery, or serve `storage/exports/<sha256>/` copies from a private path:
  `location /data/ { alias /srv/formflow-export/; }`. Serve generated files only.

Cross-origin sites need CORS headers on the host (Cloudflare direct adds them).

## Versions and monitoring

**Retained export versions** (1–100; 0 off) keep content-addressed local copies with manifests under
`storage/export-versions/<sha256>/<version>/`. They are excluded from Git and backups and are **not** erased
when a submission is deleted.

Status shows per-file count/size/checksum, per-target state, worker heartbeat, job duration, peak memory
and the last 100 operations.

## Deletion and GDPR limits

Deleting (or, with approved-only, rejecting) a submission updates future exports. Git history, old filenames,
backups, CDN caches, previous deployments and retained versions can still hold copies, and disabling a target
does not retract published files. Erasure may need history rewriting, cache purges and backup expiry — don't
publish data you can't remove.
