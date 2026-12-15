# FormFlow

Minimal self-hosted PHP backend for HTML forms (like Web3Forms/Formspree) — no heavy framework, SQLite storage.

- Per-form recipients, redirects, rate limits, uploads, API keys.
- CAPTCHA (Turnstile, hCaptcha, reCAPTCHA v2, Friendly Captcha), honeypot, keyword filter, IP blocklist.
- Email, Discord, Slack, Telegram and generic webhooks, with queues and retries.
- Admin panel: submissions, analytics, templates, auto-replies, audit log, backups.
- Optional public exports (JSON/CSV/XML/JSONL) with Git, S3, SFTP and Cloudflare Pages delivery.

## Quick start

Needs PHP 8.4.1+, Composer and the `curl fileinfo json mbstring pdo pdo_sqlite` extensions.

```bash
composer install
cp .env.example .env          # or run the install wizard
php -S localhost:8080 -t public
```

Test a form (`contact` in `config/forms.php`; use `captcha_provider => 'none'` locally):

```bash
curl -X POST http://localhost:8080/contact -H "Origin: https://example.com" \
  -H "Accept: application/json" -F name=Gabriel -F email=g@example.com -F message=Hi
```

Docker: `docker compose up -d --build` (see [Setup](docs/setup.md)).

## Documentation

| Doc | Contents |
|---|---|
| [Setup](docs/setup.md) | Install, Docker, admin access, per-form and global configuration |
| [Architecture](docs/architecture.md) | Request, validation, storage, mail queue and export flow (Mermaid diagram) |
| [Database](docs/database.md) | Tables, indexes, FTS5 search index and migrations |
| [Operations](docs/operations.md) | Queues, workers, monitoring, backup/restore, export destinations, symlink rule, troubleshooting, retention/GDPR, analytics API |
| [Webhooks](docs/webhooks.md) | Signed outgoing webhooks and how to verify them |
| [Exports](docs/exports.md) | Public exports, Git sync, S3/SFTP/Cloudflare, scheduling, incremental mode |
| [Development](docs/development.md) | Tests, static analysis, releases |

## Friends & alternatives

FormFlow isn't trying to replace anyone. These are unique projects in their own right, each with its own strengths and philosophy, and we're happy to share the space and learn from them:

- [FormLander](https://github.com/karloscodes/formlander) – a self-hosted Go backend with a broader feature set.
- [Web3Forms](https://web3forms.com/) – a polished hosted service with a free tier.
- [Formspree](https://formspree.io/) – a long-standing hosted option with a free tier.

Pick whatever fits your project best. If FormFlow's simple PHP + SQLite approach suits you, we'd love to have you.
