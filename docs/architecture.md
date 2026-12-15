# Architecture

How a submission travels through FormFlow today. Derived from `src/AppRouter.php`,
`src/FormHandler.php`, `src/MailDeliveryWorker.php` and `src/FormExportService.php`.
Only behaviour that exists in the code is described here.

## Flow

```mermaid
flowchart TD
    A[POST /form-id] --> R[AppRouter::dispatch]
    R -->|no .env| I[redirect to /install]
    R -->|IP in blocked_ips| X403[403 Forbidden]
    R --> H[FormHandler::handle]

    H --> V1{Origin allowed?<br/>API key valid?}
    V1 -->|no| E422[422 JSON error]
    V1 -->|yes| V2{Honeypot _website filled?}
    V2 -->|yes| B1[store as blocked_honeypot<br/>respond 200 success]
    V2 -->|no| V3{Spam keyword filter}
    V3 -->|spam| B2[store as blocked_spam<br/>respond 200 success]
    V3 -->|ok| V4{CAPTCHA verified?}
    V4 -->|no| E422b[422 CAPTCHA failed]
    V4 -->|yes| V5{Rate limit per IP / daily}
    V5 -->|exceeded| E429[429]
    V5 -->|ok| V6[Field rules + routing rules]

    V6 --> S[(SqliteSubmissionRepository::create<br/>table submissions)]
    S -->|MAIL_DELIVERY_MODE=sync| M1[MailService::send now]
    M1 -->|ok| SENT[status sent]
    M1 -->|error| FAIL[status failed, HTTP 500]
    S -->|MAIL_DELIVERY_MODE=queue| Q[status pending_mail]

    Q --> W[bin/formflow mail:work<br/>MailDeliveryWorker::process]
    W --> C{claimMail<br/>attempts < MAIL_MAX_ATTEMPTS}
    C -->|send ok| SENT
    C -->|send error, attempts left| Q2[failed, retry after backoff]
    C -->|send error, exhausted| FAIL2[failed, terminal<br/>mail:retry-failed resets]
    Q2 --> W

    S --> WH[Webhook notifier<br/>Discord / Slack / Telegram / generic]
    WH -->|queue mode| WQ[(webhook_deliveries)]
    WQ --> WW[bin/formflow webhooks:retry]

    S -.->|SQL triggers bump form_export_changes| EC[(form_export_changes)]
    EC --> EW[bin/formflow exports:work<br/>or exports:run / admin / API trigger]
    EW --> ES[FormExportService::run]
    ES --> F[storage/exports/sha256 of form id/filename]
    ES -->|sync or worker| D[ExportDelivery: Git, S3, SFTP, Cloudflare Pages]
```

## Stages

### 1. Request routing (`AppRouter`)

`AppRouter::dispatch` takes the first URL path segment and handles, in order: `install`,
redirect to `/install` when `.env` is missing, `/` (home), `health`, `api/delivery-status`,
`api/exports/<form>/trigger`, `api/analytics`, `admin` and `admin/*`; anything else is treated as a form id and passed to
`dispatchForm`. `dispatchForm` rejects blocked client IPs (403), calls `FormHandler::handle`, and maps
`InvalidArgumentException` to 422 and any other exception to a logged 500. A browser (no
`Accept: application/json`) with a configured `success_redirect` gets a 303 redirect.

### 2. Validation (`FormHandler::handle`)

Order matters; each gate runs before more expensive ones:

1. Form exists (404), method is POST (405).
2. Origin / Referer against `allowed_origins`.
3. API key (`_key`), checked before any rate-limit accounting.
4. Honeypot `_website`, plus the optional per-form `honeypot_field`: logged as `blocked_honeypot` (subject to a blocked-log budget) and answered with a fake success. With the optional `min_fill_seconds`, the hidden `_ts` stamp is checked next: a missing or malformed stamp is logged as `blocked_spam` with the same fake success, while a valid but too recent (or future) stamp gets a visible 422 so a human with a skewed clock is not silently dropped. `_ts` is client-supplied, so this only deters naive bots.
5. Text fields (max 100 fields, 10000 characters each) and uploads (size, count, extension and MIME checks).
6. `email` field syntax, keyword filter (`blocked_patterns`, status `blocked_spam`).
7. CAPTCHA (`turnstile`, `hcaptcha`, `recaptcha`, `friendlycaptcha`, or `none`).
8. Per-IP and daily rate limit (`SqliteRateLimiter`).
9. `FormRules` field rules and routing rules (recipient and delivery channels).

On any failure after uploads were stored, the files are deleted.

### 3. Storage

`SqliteSubmissionRepository::create` inserts the row. Status is `pending_mail` when mail is
deferred (queue mode), otherwise `received`. Only a keyed hash of the IP is stored. See [database.md](database.md).

### 4. Mail queue and delivery

- **Sync mode** (`MAIL_DELIVERY_MODE` unset or not `queue`): the handler sends immediately, marks `sent`, or marks `failed` and returns a 500. An auto-reply is attempted after success; its failure is only logged.
- **Queue mode:** the handler answers "Submission accepted." and `MailDeliveryWorker` delivers later. `process()` selects due `pending_mail` and `failed` rows (`findDueMail`), claims each one atomically (`claimMail`, which also honours a 900 s stale lock), sends, then marks `sent` or `failed` with a jittered exponential delay. After `MAIL_MAX_ATTEMPTS` the row stays `failed` and is no longer retryable until `retryFailed()` (`mail:retry-failed`) starts a new budget.
- Notification subjects and the auto-reply are rendered by `MessageTemplates` (`{{field}}` placeholders, per-form `default_language` and `translations`, language taken from the `language`, `lang` or `locale` field with fallback to the default language and then the base text). Admin resend uses the same templates.
- Webhook notifications are fired by `FormHandler` after storage; when `WEBHOOK_SIGNING_SECRET` is set each request carries `X-FormFlow-Timestamp` and `X-FormFlow-Signature` ([webhooks.md](webhooks.md)); in queue mode they persist in `webhook_deliveries` and are retried by `webhooks:retry`.

### 5. Export (`FormExportService`)

Insert, approval, payload update and delete on `submissions` fire SQL triggers that bump
counters in `form_export_changes`; nothing is exported inline. A run is started by
`exports:work` (cron/worker), `exports:run --form=ID`, the admin UI or the webhook trigger endpoint.
`run()`:

1. Takes a per-form lock (`job.lock`), then decides whether it is due (interval, debounce, cron, failure backoff) when run by the worker.
2. Streams approved, filtered rows (`iteratePublic`) into a spool (full mode) or an incremental delta.
3. Writes every output file to a temp file, then renames each into `storage/exports/<sha256 of form id>/`. Unchanged content is not rewritten.
4. Optionally saves a retained version.
5. When syncing, delivers to each target (Git first, then others) via `ExportDelivery`, recording per-target status; state is kept in `storage/runtime/exports/<sha256>/state.json`.

Details of formats, filters and destinations are in [exports.md](exports.md); paths and the symlink rule are in [operations.md](operations.md).
