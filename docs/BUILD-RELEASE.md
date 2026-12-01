# Build and release

How an image is produced from this fork. Pointing a running install at that image is not described in this repository.

## Rule

The running install is not where code is edited. A change belongs in git on `origin` (`https://github.com/TimeWizard007/familywell`) and then in an image built from `Dockerfile`.

`docker exec` and `docker cp` are not a release. Edits inside a container disappear the next time that container is created from its image. Editing application storage can also damage `app.key`. Replacing that key logs everyone out and makes encrypted data unreadable.

## What the Dockerfile builds

Two stages:

1. `node:22-alpine` runs `npm ci` and `npm run build`.
2. `dunglas/frankenphp:1-php8.3` installs `pdo_pgsql`, `pdo_sqlite`, `intl`, `bcmath`, `opcache`, `zip`, and `pcntl`, installs Composer dependencies without dev packages, and copies `public/build`.

The Dockerfile stops the build when the base image has PHP older than 8.3.36. Upstream Compose sets `pull: true` on build so Docker does not keep a stale FrankenPHP layer. A local `docker build` needs `--pull` for the same reason.

`docker/start.sh` is the app command. It migrates on start. It does not start the scheduler or Reverb. Those Artisan commands can run in other containers from the same image. How a particular install does that is outside this repository.

## Tags

| Image | Meaning |
|---|---|
| `ghcr.io/bvdr/familywell:v1.3.0` | Upstream tag for git `8d9bb3a`. No invite-only registration. Do not overwrite it, and do not push a fork build under this tag. |
| `ghcr.io/bvdr/familywell:stable` | Default `image:` in this repository's `docker-compose.yml`. Upstream moving tag. This fork never publishes `:stable`. |
| `ghcr.io/bvdr/familywell:latest` | Upstream moving tag for familywell.co. This fork never publishes `:latest`. |
| `ghcr.io/timewizard007/familywell:<sha>` | Commit-SHA tag from a manual `build-image` run. |
| `ghcr.io/timewizard007/familywell:v1.3.0-invite.3` | Fork release for task due times + reminders (FW-002). Exact tag, plus series `:v1.3.0-invite`. Prior: `:v1.3.0-invite.2`. |
| `ghcr.io/timewizard007/familywell:v1.3.0-invite.4` | Proposed fork release for advanced reminders + snooze (FW-003). Exact tag; series `:v1.3.0-invite` moves on tag push. |

`build-image.yml` and `release.yml` always lower-case `github.repository_owner` before building the image path (`TimeWizard007` → `timewizard007`). GHCR rejects mixed-case repository names. Do not overwrite tags in `ghcr.io/bvdr/familywell`.

## Workflows in this fork

| File | When it runs | What it does |
|---|---|---|
| `.github/workflows/tests.yml` | Push and pull request to `main` and `dev`. Skips `docs/**` and `**.md`. | PHP 8.4, Composer, Node 22, `npm run build`, Pest, viewport tests. `contents: read` only. |
| `.github/workflows/lint.yml` | Push and pull request to `main` and `dev`. | Pint, frontend format, frontend lint. `contents: read` only. Auto-commit remains disabled. |
| `.github/workflows/build-image.yml` | **Manual only** (`workflow_dispatch`). | Builds and pushes `ghcr.io/<owner>/familywell:<sha>`, and an optional extra tag from the input. Refuses reserved tags `stable`, `latest`, and `dev`. No deploy step. |
| `.github/workflows/release.yml` | Push of a tag matching `v*.*.*` (includes `v1.3.0-invite.1`). | Publishes the exact version tag. For `vX.Y.Z-<label>.N`, also moves `:vX.Y.Z-<label>`. Promotes an existing SHA image when present; otherwise builds. Never writes `:stable`, `:latest`, or `:dev`. No DigitalOcean step. |

Pushing an ordinary branch (`main`, `dev`, or a feature branch) does **not** publish an image. There is no DigitalOcean App Platform deploy workflow in this fork. Upstream `deploy.yml` was removed.

## Version numbers

Keep these apart:

| Kind | Current value |
|---|---|
| Upstream git tag | `v1.3.0` (`8d9bb3a`). The matching producer image does not contain invite-only registration. |
| In-app "What's new" | `resources/changelog.json` version `1.16`, dated 2026-12-01 (snooze + more reminder options). Prior release notes: `1.15` (due time + reminders). |
| Fork image tag | Proposed `v1.3.0-invite.4` (this release). Prior preferred: `v1.3.0-invite.3`. |

Which image a given install runs is outside this repository.

## Local build, not a release

Requires Docker and a checkout. Uses no production secrets and no production env file.

```bash
git fetch origin
git checkout work/invite-only-registration
git pull origin work/invite-only-registration
docker build --pull -t familywell:local .
```

Check the result before any registry push:

```bash
docker image inspect familywell:local --format '{{.Id}} {{.RepoTags}}'
docker run --rm --entrypoint php familywell:local -v
```

Expect PHP `8.3.36` or newer. Do not start this image with a production env file.

## Publishing

Not done. Two deliberate paths:

1. **Manual SHA build** — run `build-image` in GitHub Actions. Optional extra tag; never `stable` / `latest` / `dev`.
2. **Version release** — create and push a tag such as `v1.3.0-invite.1`. That triggers `release.yml`.

A future push uses `docker login ghcr.io` with an existing credential, or the workflow's `GITHUB_TOKEN`. Do not write that credential into the repo or into this file.

## After a fork image is what an install runs

`GET /register` is a 302 to `/login`. An existing account can still request an email code with no invitation. A new address without an invitation must not create a user.

On a brand-new empty database, create the first account with `php artisan familywell:bootstrap you@example.com`, then sign in with an email code and finish onboarding. See [SECURITY.md](SECURITY.md).

Returning an install to `ghcr.io/bvdr/familywell:v1.3.0` restores public registration. It does not undo database migrations a newer image already applied. How an install is updated or rolled back is outside this repository.
