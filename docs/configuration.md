# Configuration

FamilyWell is configured entirely through environment variables in `.env`. Start from `.env.example` (`cp .env.example .env`) and fill in what you need. This page documents the variables that matter for running the app; the defaults in `.env.example` are enough to boot a local instance on SQLite.

> **Secrets never live in the repo.** `.env` and all credential files are git-ignored. In production, set these as your platform's secret env vars (for example, encrypted App Platform variables or Docker secrets), not in a committed file.

## Application

| Variable | Default | Notes |
|---|---|---|
| `APP_NAME` | `FamilyWell` | Shown in the UI and emails. |
| `APP_ENV` | `local` | `production` in production. |
| `APP_KEY` | generated | The encryption key. The Docker image generates one on first start and keeps it in the `storage` volume (`storage/app.key`), so you don't need to set it. If you do set it, it wins. Outside Docker, generate one with `php artisan key:generate --show`. Never change it on a running install: people get logged out and encrypted data becomes unreadable. |
| `APP_DEBUG` | `true` | Set to `false` in production. |
| `APP_URL` | `http://localhost` | The public URL the app is served from. Use `https://` when the browser origin is HTTPS. |
| `OCTANE_HTTPS` | `false` | Leave unset or `false` for HTTP-only installs, including the default Docker Compose on `http://localhost:8000`. Set `true` when a reverse proxy terminates TLS, so generated asset and redirect URLs use `https://`. |
| `TRUSTED_PROXIES` | empty | Comma-separated proxy IPs or CIDRs. Empty ignores `X-Forwarded-*` headers. Set the reverse-proxy address that connects to the app. Never use `*` unless you understand that only the immediate peer is then trusted. |
| `APP_TRUSTED_HOSTS` | empty | Extra Host values accepted in production, comma-separated. `APP_URL`'s host and loopback are always included. |
| `SESSION_SECURE_COOKIE` | unset | Set `true` on HTTPS deployments. Unset follows the request and needs `TRUSTED_PROXIES` behind a reverse proxy. Leave unset on HTTP-only localhost. |

## Database

Local development defaults to SQLite (no server needed). Production uses PostgreSQL.

| Variable | Notes |
|---|---|
| `DB_CONNECTION` | `sqlite` locally, `pgsql` in production. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | PostgreSQL connection (ignored for SQLite). |
| `DB_SSLMODE` | e.g. `require` for managed Postgres. |

For SQLite, create the file once: `touch database/database.sqlite`.

## Sessions, cache, and queue

| Variable | Default | Notes |
|---|---|---|
| `SESSION_DRIVER` | `database` | |
| `CACHE_STORE` | `database` | Use `redis` in production for speed. |
| `QUEUE_CONNECTION` | `database` | Background jobs; `redis` recommended in production. |

The `composer dev` script runs a queue worker for you locally. In production, run `php artisan queue:work` (or the queue container in `docker-compose.yml`).

## Realtime (Laravel Reverb)

Live updates between family members use WebSockets via Laravel Reverb.

| Variable | Notes |
|---|---|
| `BROADCAST_CONNECTION` | `log` disables realtime (fine for local); `reverb` enables it. |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Reverb credentials. `APP_KEY` is a public client identifier; the secret is not. |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Where the Reverb server is reachable. |
| `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | The `VITE_` copies are bundled into the client, so they must be the **public** values only. |

Realtime is optional. With `BROADCAST_CONNECTION=log` the app works fully; members just refresh to see each other's changes. With Docker Compose, the Reverb server only starts with `docker compose --profile realtime up -d`; see [Realtime updates](self-hosting.md#realtime-updates).

## File storage (receipts and uploads)

Receipts, vehicle documents and photos use the private local disk in `storage/app/private` by default. That directory is on the Docker `storage` volume, so files survive container recreation. Leave the R2 variables empty for a self-hosted install.

Set `R2_ACCESS_KEY_ID` only when you want Cloudflare R2 (S3-compatible) instead. Uploads then go to that private bucket and are still served through signed-in app routes, never from a public bucket URL.

| Variable | Notes |
|---|---|
| `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY` | Optional R2 credentials. Empty keeps media on local storage. |
| `R2_BUCKET` | Bucket name. Defaults to `familywell`. |
| `R2_ENDPOINT` | R2 S3 API endpoint. |
| `FILESYSTEM_DISK` | Laravel default disk. Leave `local` unless you have a separate reason to change it. Media does not follow `AWS_*`. |

`AWS_*` configures Laravel's unused `s3` disk. It does not turn on FamilyWell media storage.

## Mail

Standard Laravel mail settings (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`). Locally, `MAIL_MAILER=log` writes emails to the log instead of sending them.

## AI receipt scanning (optional)

| Variable | Notes |
|---|---|
| `GEMINI_API_KEY` | A Google Gemini API key. When set, the **Scan receipt** action appears on spends and reads a photo into pre-filled fields (amount, currency, date, category, shop, note). Leave blank to disable the feature entirely (no button, endpoint 404s). |
| `GEMINI_MODEL` | Optional override. Defaults to `gemini-3-flash-preview`, which reads messy, rotated, multilingual receipts reliably at roughly $0.001 per scan. |

Get a free key at [aistudio.google.com/apikey](https://aistudio.google.com/apikey). Receipts are personal financial data, so use a paid-tier key in production (Google's free tier may use submitted data for training).

## AI categorisation (optional)

| Variable | Notes |
|---|---|
| `TYPESAFE_API_KEY` | A [TypeSafe](https://typesafe.ai) API key (Jev). When set: any shopping item saved into the catch-all **Other** aisle is sent (name, quantity, note) right after the response and moved to the best-fitting aisle of that shop; every expense saved into the catch-all **Other** category gets the same treatment (note, amount, list); and Spending settings gains a **Sort "Other" with AI** tool that walks every expense still in "Other" with a progress bar for the backlog. Leave blank to disable both. |
| `TYPESAFE_MODEL` | Optional override. Defaults to `jev-latest`. |

Only records that sit in "Other" are ever sent or changed, so a manual choice always wins and the spending tool is safe to re-run.

## After changing configuration

In production, clear the cached config so changes take effect:

```bash
php artisan config:clear   # or: php artisan config:cache
```
