# Self-hosting

FamilyWell ships as a single image (FrankenPHP running Laravel Octane, with the frontend built in). The same image runs locally, self-hosted, and in the cloud. The repo includes a `docker-compose.yml` that brings up everything you need: the app, PostgreSQL and Redis, plus an optional Reverb WebSocket server for realtime updates.

## Install

You only need Docker (with Compose 2.24 or newer) on an x86-64 server. In an empty folder:

```bash
curl -fsSL https://raw.githubusercontent.com/bvdr/familywell/main/docker-compose.yml -o docker-compose.yml && docker compose up -d
```

That's it. FamilyWell is on **http://localhost:8000** a few seconds later. This default install is HTTP-only: leave `OCTANE_HTTPS` unset and leave `TRUSTED_PROXIES` empty. On first start the container generates its encryption key (kept in the `storage` volume) and sets up the database, and it applies new migrations on every start after that.

**Create your account:** open the app and sign up with your email. Sign-in uses a 6-digit code sent by email. Until you [set up mail](configuration.md#mail), the email is written to the app's log instead, so read the code from there:

```bash
docker compose logs app | grep "FamilyWell code"
```

The first account creates a family. Then turn features on in **Settings → Modules**.

**Settings** go in a `.env` file next to `docker-compose.yml` (all optional, see the [configuration reference](configuration.md)): your domain in `APP_URL`, mail, optional Cloudflare R2, and so on. Run `docker compose up -d` again after changing it. Realtime updates are optional and off by default, see [Realtime updates](#realtime-updates). Receipts, vehicle documents and photos are stored in the `storage` volume unless you set `R2_ACCESS_KEY_ID`.

### On ARM, or running your own changes

The prebuilt image is x86-64 only. On ARM (Raspberry Pi, Apple Silicon, Ampere), or to run a modified copy, clone the repo and build the image yourself. It does the same first-run setup:

```bash
git clone https://github.com/bvdr/familywell.git
cd familywell
docker compose up -d --build
```

### Before exposing it publicly

The compose file ships with defaults meant for trying it out. For a real deployment:

- **Change the database password.** Set `POSTGRES_PASSWORD` (the `db` service) and the matching `DB_PASSWORD` (the `app` and `reverb` services) to a strong value.
- Set `APP_URL` and the `REVERB_PUBLIC_*` values to your real domain and scheme (`https`).
- Put a reverse proxy (Caddy, nginx, Traefik) in front for TLS, and point it at the app (`8000`), plus Reverb (`8080`) if you turned on realtime.
- Behind HTTPS, set `OCTANE_HTTPS=true` and `SESSION_SECURE_COOKIE=true`. Set `TRUSTED_PROXIES` to the reverse-proxy address that actually connects to the app. Leave `TRUSTED_PROXIES` empty on a direct HTTP install. Recreate the app container after changing these values, then open `/login` on the public HTTPS URL and confirm the page's `/build/` assets are `https://`. A cold browser that receives `http://` assets on an HTTPS page will block them. See [HTTPS behind a reverse proxy](#https-behind-a-reverse-proxy).
- **Keep Postgres and Redis off the network.** The compose file binds them to `127.0.0.1` (since v1.1.0). If your copy still says `"5432:5432"` or `"6379:6379"`, change it: Docker's published ports bypass host firewalls like ufw, so those lines expose your database to the internet.
- Set up [mail](configuration.md#mail) so sign-in codes and invites reach people.
- **Back up two volumes:** `dbdata` (the database) and `storage` (uploaded receipts, documents, photos and the encryption key). Losing the key makes encrypted data unreadable. Recreating the app container keeps those files because they live on the `storage` volume. Cloudflare R2 remains optional; see [file storage](configuration.md#file-storage-receipts-and-uploads).

### HTTPS behind a reverse proxy

Keep the HTTP-only install above for local trying-out. For a public HTTPS deployment, terminate TLS on the reverse proxy and set these in `.env`:

```bash
APP_URL=https://familywell.example
OCTANE_HTTPS=true
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=<proxy-ip-or-cidr>
APP_TRUSTED_HOSTS=familywell.example
```

`OCTANE_HTTPS=true` makes generated asset and redirect URLs use `https://`. Without it, a login page served over HTTPS can still emit `http://` `/build/` URLs, and a cold browser blocks those as mixed content. `/login` can still return 200 in that state, so check the asset URL scheme, not only the status code.

Set `TRUSTED_PROXIES` to the address of the reverse proxy that connects to the app. An empty value ignores `X-Forwarded-*` headers, which is the correct default for HTTP-only localhost. Do not set `TRUSTED_PROXIES=*` unless you understand that only the immediate peer is then trusted. Direct clients that are not that proxy must not be able to spoof HTTPS, host or client IP.

If realtime is enabled, set `REVERB_PUBLIC_SCHEME=https` and proxy Reverb on the public HTTPS host as well. Recreate the app container after changing `.env`. Then open the public HTTPS `/login` in a fresh browser profile and confirm CSS and JavaScript load.

## Image tags

The compose file uses `ghcr.io/bvdr/familywell:stable`. The image is public, so no login is needed.

| Tag | What it is |
|---|---|
| `stable` | The latest release. Recommended for self-hosting. |
| `v1.2.3` / `v1.2` | A specific release, if you want to pin and upgrade on your own schedule. Releases are listed on [GitHub Releases](https://github.com/bvdr/familywell/releases). |
| `latest` | Every merge to `main`, the same image familywell.co runs. Newest features, and also half-finished preview modules. |

A release is the exact image familywell.co already ran for that commit, not a separate build. To pin a release, change the `image:` lines in `docker-compose.yml`. You can also run the image directly against your own Postgres and Redis by passing the [environment variables](configuration.md) it needs.

## Upgrading

```bash
docker compose pull && docker compose up -d     # add --profile realtime if you run Reverb
```

Migrations run automatically when the container starts. With `:stable` that moves you to the newest release; with a `vX.Y.Z` tag, edit the tag first. If you build from a clone instead: `git pull && docker compose up -d --build`.

**Coming from v1.1 or older?** Download the new `docker-compose.yml` (the install command above) first. It adds the `storage` volume and the automatic setup. Keep your `.env`: an `APP_KEY` set there still wins over the generated one, so nobody gets logged out.

### Keeping PHP patched

PHP itself comes from the base image (`dunglas/frankenphp:1-php8.3`), not from this repo. Docker keeps a cached copy of it, so a PHP security release only reaches you when you build with `--pull` (the compose file now does this on every build) or pull a fresh prebuilt image. Check what you're running:

```bash
docker compose exec app php -v
```

**October 2026 (PHP2Shell, CVE-2026-109618 / CVE-2026-109619):** you need **PHP 8.3.36 or newer**. Older versions allow unauthenticated remote code execution. See the [php.net advisory](https://www.php.net/archive/2026.php). If `php -v` shows 8.3.35 or older after upgrading, the patched base image isn't out yet or wasn't pulled: run `docker compose build --pull` again.

## Realtime updates

Without realtime the app works fully; family members just refresh to see each other's changes. To have changes appear live, run the bundled Reverb WebSocket server:

1. Add to `.env` (and change `BROADCAST_CONNECTION=log` to `reverb`):

   ```bash
   BROADCAST_CONNECTION=reverb
   REVERB_APP_ID=<any short id, e.g. from: openssl rand -hex 4>
   REVERB_APP_KEY=<openssl rand -hex 16>
   REVERB_APP_SECRET=<openssl rand -hex 32>
   ```

2. Start it with the `realtime` profile:

   ```bash
   docker compose --profile realtime up -d
   ```

Reverb listens on port `8080`. Behind a reverse proxy, set the `REVERB_PUBLIC_HOST` / `REVERB_PUBLIC_PORT` / `REVERB_PUBLIC_SCHEME` values in `docker-compose.yml` to the address browsers use.

See **[configuration.md](configuration.md)** for the complete environment variable reference.

## Troubleshooting

**The app container keeps restarting with `worker public/frankenphp-worker.php has not reached frankenphp_handle_request()`.**
FrankenPHP's message never says why. From v1.2.1 the container checks the app boots before starting it, and prints the real error instead (`docker compose logs app`). The usual causes:
- `APP_KEY` is set but malformed. It must look like `base64:` followed by 44 characters. Remove the `APP_KEY` line from `.env` to let the container generate one.
- `APP_KEY` is empty on v1.1 or older. Download the current `docker-compose.yml` (see [Install](#install)), which generates the key for you.

If it still fails, open an issue with the output of `docker compose logs app`.

**`docker pull` fails with `denied` or `forbidden`.**
The image is public, so this almost always means Docker is sending an old, expired GitHub login. Run `docker logout ghcr.io` and pull again.

**`no matching manifest for linux/arm64`.**
The prebuilt image is x86-64 only. Build it yourself, see [On ARM](#on-arm-or-running-your-own-changes).

**No sign-in code arrives.**
Mail isn't set up yet, so the email went to the log: `docker compose logs app | grep "FamilyWell code"`.

**The HTTPS login page is blank, or the browser reports mixed content.**
The HTML arrived, but `/build/` assets were requested over `http://`. Set `OCTANE_HTTPS=true` and `SESSION_SECURE_COOKIE=true`, set `TRUSTED_PROXIES` to the reverse-proxy address, recreate the app container, then reload `/login` on the public HTTPS URL and confirm the asset URLs are `https://`. HTTP-only localhost installs should leave `OCTANE_HTTPS` unset so assets stay `http://`.
