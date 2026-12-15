# Database

FormFlow uses a single SQLite file: `DATABASE_PATH` (default `storage/submissions.sqlite`,
relative paths are resolved against the application root). Every repository class opens it with
`PRAGMA journal_mode = WAL` and `PRAGMA busy_timeout = 5000`; the submission repository also sets
`PRAGMA foreign_keys = ON`. There is no separate migration tool: each repository creates or
upgrades its own tables when it is constructed.

## Tables

| Table | Repository | Purpose |
|---|---|---|
| `submissions` | `SqliteSubmissionRepository` | One row per accepted or blocked submission |
| `submissions_search` | `SqliteSubmissionRepository` | FTS5 search index over `submissions` (see below) |
| `form_export_changes` | `SqliteSubmissionRepository` | Per-form change counters that drive export triggers |
| `forms` | `SqliteFormRepository` | Forms created in the admin UI (`config_json`), merged with `config/forms.php` |
| `form_api_keys` | `SqliteFormApiKeyRepository` | Per-form API key (`form_id` primary key, `api_key` unique) |
| `webhook_deliveries` | `SqliteWebhookDeliveryRepository` | Webhook queue and delivery log |
| `rate_limit_hits`, `blocked_log_budget` | `SqliteRateLimiter` | Rate-limit hits and the daily budget for logging blocked spam |
| `admin_users` | `SqliteAdminUserRepository` | Admin accounts (`username` unique, `password_hash`, `totp_secret`) |
| `admin_ip_whitelist` | `SqliteAdminWhitelistRepository` | Allowed admin IPs/CIDRs (`ip_or_cidr` unique) |
| `audit_log` | `SqliteAuditLogRepository` | Admin audit trail |
| `totp_replay_steps` | `SqliteTotpReplayGuard` | Used TOTP steps, `UNIQUE(identity, step)` |

### `submissions`

Base columns: `id` (autoincrement), `form_id`, `payload` (JSON text), `ip_hash`, `status` (default `received`),
`error_message`, `created_at`, `sent_at`, `reviewed_at`.

Columns added by `upgradeSubmissionColumns`: `publication_approval` (default `pending`), `delivery_recipient`,
`internal_notes`, `internal_tags`, `geo_country`, `geo_city`, `reviewed_at`, `locked_at`, `mail_attempted_at`,
`mail_attempts` (default 0), `mail_next_attempt_at`, `mail_retryable` (default 1).

Status values used by the code: `received`, `pending_mail`, `sent`, `failed`, `blocked_honeypot`, `blocked_spam`.

Indexes:

- `idx_submissions_form_id (form_id)`
- `idx_submissions_publication (form_id, publication_approval, id)`
- `idx_submissions_status (status)`
- `idx_submissions_created_at (created_at)`
- `idx_submissions_form_status_created_at (form_id, status, created_at)`

### `submission_history`

One row per admin action on a submission: `id`, `submission_id` (foreign key to `submissions`, `ON DELETE CASCADE`),
`actor` (admin username), `event`, `detail` (never the note text), `created_at`. Index
`idx_submission_history_submission(submission_id, id)`. Written by the admin controller for notes or tags saved,
review, publication approval, status change after resend and bulk tag changes; automatic status changes by the mail
worker are not recorded. Shown on the submission detail page.

### `form_export_changes`

Primary key `form_id`; integer counters `revision`, `create_revision`, `approval_revision`,
`update_revision`, `delete_revision`, `webhook_revision`, plus `changed_at` (unix time). Four triggers on
`submissions` (`form_export_create`, `form_export_approval`, `form_export_update`, `form_export_delete`) increment
them: insert; change of `publication_approval`; change of `payload`; delete. The webhook counter is bumped by `queueExport`.

### `webhook_deliveries`

Columns: `id`, `form_id`, `channel`, `status`, `attempts`, `error_message`, `created_at`, `sent_at`, `url`,
`payload_json`, `next_attempt_at`, `locked_at`, `delivery_id`. Older databases get the later columns via
`ALTER TABLE ... ADD COLUMN`. Trigger `webhook_delivery_id` assigns `delivery_id` (`ff-` plus random hex) when missing.
Indexes: `idx_webhook_deliveries_created_at (created_at)`, `idx_webhook_deliveries_pending (status, next_attempt_at)`.

Other indexes: `idx_audit_log_created_at (created_at)`, `idx_rate_limit_hits_form_ip (form_id, ip_hash, created_at)`.

## Full-text search: `submissions_search`

```sql
CREATE VIRTUAL TABLE submissions_search USING fts5(x, tokenize = 'trigram')
```

The table has one column, `x`, and its `rowid` equals `submissions.id`. `x` is the concatenation (space separated)
of these `submissions` columns:

```
form_id, status, error_message, payload, internal_notes, internal_tags
```

(`error_message`, `internal_notes` and `internal_tags` are wrapped in `COALESCE(..., '')`.) The admin tag filter narrows candidates through this index and then checks the exact tag with `json_each` on `internal_tags`. Admin search
uses `id IN (SELECT rowid FROM submissions_search WHERE x LIKE :search ESCAPE '\')` with `%`, `_` and `\` escaped,
so it is a case-insensitive substring match served by the trigram index (terms shorter than three characters
are not accelerated by the index).

The index is kept in sync by three triggers on `submissions`, so no repository method updates it directly:

| Trigger | Fires | Action |
|---|---|---|
| `submissions_search_ai` | AFTER INSERT | insert `(new.id, document)` |
| `submissions_search_au` | AFTER UPDATE | delete the old row, insert the new document |
| `submissions_search_ad` | AFTER DELETE | delete the row for `old.id` |

## How migrations run

Migrations are idempotent and run in the repository constructor, i.e. on the first request or CLI command that
touches the database (`SqliteSubmissionRepository::createSchema`):

1. `CREATE TABLE IF NOT EXISTS submissions`.
2. `upgradeSubmissionColumns()`: compares `PRAGMA table_info(submissions)` with the required column list. If nothing is
   missing it returns without locking. Otherwise it runs `BEGIN IMMEDIATE`, re-reads the columns (another process may
   have finished the upgrade), adds each missing column with `ALTER TABLE ... ADD COLUMN`, back-fills legacy rows
   (`mail_attempts = 1` for `sent`/`failed`, `mail_retryable = 0` for `sent`) only when those columns were just added,
   then `COMMIT` (or `ROLLBACK` and rethrow).
3. `CREATE INDEX IF NOT EXISTS` for the five submission indexes.
4. `createSearchIndex()`: `searchIndexIsCurrent()` compares `PRAGMA user_version` with `SCHEMA_VERSION` (currently 1;
   a higher stored value is left alone). If the database is older, it takes `BEGIN IMMEDIATE`,
   re-checks, then drops the three triggers and the table, recreates the FTS5 table, backfills it from
   `submissions` and recreates the triggers, and sets `user_version`, all in one transaction. A database from before
   notes/tags were indexed (version 0) is therefore rebuilt once on the next start and then stamped; large tables make
   that first start slower. Parallel starters wait on the write lock and skip the rebuild.
5. `submission_history` and its index are created with `CREATE ... IF NOT EXISTS`.
6. `createExportChangeTracking()`: `CREATE TABLE/TRIGGER IF NOT EXISTS` for `form_export_changes` and its triggers.

The other repositories use `CREATE TABLE IF NOT EXISTS` and, where columns were added later
(`admin_users.totp_secret`, `webhook_deliveries` extra columns), a `PRAGMA table_info` check followed by
`ALTER TABLE ... ADD COLUMN` without an explicit transaction.

There are no down-migrations, and only the search index is tracked by `user_version`. Take a backup before upgrading the application
([operations.md](operations.md#backups)).
