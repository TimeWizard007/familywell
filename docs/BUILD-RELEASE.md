# Build and release

How an image is produced from this fork. Pointing a running install at that image is not described in this repository.

## Rule

The running install is not where code is edited. A change belongs in git on `origin` (`https://github.com/TimeWizard007/familywell`) and then in an image built from `Dockerfile`.

`docker exec` and `docker cp` are not a release. Edits inside a container disappear the next time that container is created from its image. Editing application storage can also damage `app.key`. Replacing that key logs everyone out and makes encrypted data unreadable.

## What the Dockerfile builds

Two stages:

1. `node:22-alpine` runs `npm ci` and `npm run build`.
2. `dunglas/frankenphp:1-php8.3` installs `pdo_pgsql`, `pdo_sqlite`, `intl`, `bcmath`, `opcache`, `zip`, `pcntl`, and `redis`, installs Composer dependencies without dev packages, and copies `public/build`. `REDIS_CLIENT` is `phpredis`. Predis is not installed. Cache and session stay on the database. The published invite.6 image does not contain the `redis` extension.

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
| `.github/workflows/lint.yml` | Push and pull request to `main` and `dev`. | Pint, frontend format, frontend lint, TypeScript check. `contents: read` only. Auto-commit remains disabled. |
| `.github/workflows/security.yml` | Push and pull request. Also called by the publication workflows. | Action-pin checks, gate negative controls, Composer and npm audits, image integrity, Trivy, Grype, and SBOM generation. Does not publish. |
| `.github/workflows/build-image.yml` | **Manual only** (`workflow_dispatch`). | Validates the revision, then builds and pushes `ghcr.io/<owner>/familywell:<sha>`, and an optional extra tag from the input. Refuses reserved tags `stable`, `latest`, and `dev`. No deploy step. |
| `.github/workflows/release.yml` | Push of a tag matching `v*.*.*` (includes `v1.3.0-invite.1`). | Validates the tagged revision first. Publishes the exact version tag. For `vX.Y.Z-<label>.N`, also moves `:vX.Y.Z-<label>`. If a SHA image already exists, re-runs integrity, Trivy, Grype, dependency audits and the release gate against that image before promotion; otherwise builds. Never writes `:stable`, `:latest`, or `:dev`. No DigitalOcean step. |

Pushing an ordinary branch (`main`, `dev`, or a feature branch) does **not** publish an image. There is no DigitalOcean App Platform deploy workflow in this fork. Upstream `deploy.yml` was removed.

## Version numbers

Keep these apart:

| Kind | Current value |
|---|---|
| Upstream git tag | `v1.3.0` (`8d9bb3a`). The matching producer image does not contain invite-only registration. |
| In-app "What's new" | `resources/changelog.json` version `1.23`, dated 2026-12-20 (home inventory). Prior entry: `1.22` (shopping bulk actions, invite.10). |
| Fork image tag | Candidate `v1.3.0-invite.11` for home inventory on `feature/home-inventory-fw009`. The release is not created yet. Prior production: `v1.3.0-invite.10`. |

Which image a given install runs is outside this repository.

## Shopping quantity migration

`modules/shopping/database/migrations/2026_12_05_120000_add_structured_quantity.php` adds nullable columns on `shopping_items` and creates `shopping_units`. It does not read or rewrite existing quantity text. `docker/start.sh` already runs module migrations on container start, so an image that contains this migration applies it on first boot.

A second migration adds `shopping_units.name_key` and a unique `(family_id, name_key)`. On an empty `shopping_units` table, which is what an invite.5 database has after the first migration, it does not read or rewrite `shopping_items`. If duplicate labels are already stored, later rows keep their slug. The display name is shortened only far enough to stay unique and within 40 characters. Structured quantity text is rewritten to that name. If the text would pass 60 characters, the migration stops. Rows are not deleted.

The app requires the `intl` extension for that normalization. The Dockerfile installs it. A name is not stored without NFC.

Rolling the migrations back, newest first, drops `name_key` and then drops the structured columns and `shopping_units`. The quantity text remains. Amounts and custom units are not reconstructed from that text. Dropping `name_key` does not merge names that the repair already separated. Do not roll this back on a database that should keep structured amounts. Taking a producer tree that omits the migration files does not remove columns that were already added; it only stops the migrations from existing in that checkout. The sqlite test that drops the new columns and re-runs the first migration checks that old text survives that file. It is not a substitute for migrating a real invite.5 PostgreSQL database.

## Grocery catalog expansion

`modules/shopping/database/migrations/2026_12_05_180000_expand_grocery_departments.php` inserts grocery departments a family does not already have. It does not rewrite names, icons, positions, archive flags, item slugs, or shop aisle rows. A slug that already means a different department is left alone, and the new department uses the next free slug. Its `down()` method is empty on purpose: deleting the inserted rows would not be lossless once a family has used them. This file is not in the published invite.6 image. `database/migrations/2026_12_06_090000_add_shopping_ui_to_users.php` adds a nullable JSON column for one person's shopping layout. Rolling it back drops that column. The saved choices are not reconstructed. It does not change another person's row, the family sort, or a list's sort.

## Spending category names

`database/migrations/2026_12_06_140000_add_spending_ui_to_users.php` adds a nullable JSON column for one person's spending list mode and category order. Null means chronological and A to Z. Rolling it back drops the column. The saved choice is not reconstructed. It does not change another person's row.

The monthly spending total is computed in the application. It does not add a table or rewrite stored amounts. `modules/spending/database/migrations/2026_12_06_120000_add_spending_category_lifecycle.php` adds `name_key` and `archived_at` on `spending_categories`. It does not merge rows, delete rows, or rewrite the category key stored on an expense. When two names in one family normalize to the same key, the earliest row keeps its stored name and each later row gets a suffix that fits in 40 characters. Icons and colours stay. The same name in another family is left alone. If a unique suffix cannot be found, the migration stops. Rolling it back drops the two columns. A suffixed name is not restored to the earlier text, and an archive flag is not reconstructed. Expense rows stay.

## Shopping department migration

`modules/shopping/database/migrations/2026_12_05_140000_add_department_catalog.php` adds `shopping_departments`, `shopping_shop_departments`, and a nullable `shopping_aisles.catalog_slug`. It links existing aisle rows to the catalog. It does not rewrite `shopping_items.department` and it does not delete aisle rows. An exact template row, or the same slug with the same name and icon, shares one family department. A slug whose name or icon differs stays on its own aisle and gets a separate department. The slug `other` stays the single fallback.

Rolling it back drops the two tables and `catalog_slug`. Item department strings and aisle rows remain. The links are not rebuilt from those strings. Do not roll this back on a database that should keep the catalog. A sqlite test that drops the tables is not a substitute for migrating a real invite.5 PostgreSQL database. The quantity migrations stay independent of this one.

## Rollback of the shopping changes

This rollback is not lossless. It removes the catalog links, the custom-unit rows, `name_key`, and the three structured quantity columns. Quantity text, aisle rows, and item department strings remain. They are not parsed back into amounts, units, or catalog links. Shop-specific labels that lived only on `shopping_aisles.name` remain. A family rename that had been copied onto an inherited aisle remains as that aisle's stored name.

`migrate:rollback` only looks at the latest batch unless `--step` reaches the migration. `--path` does not select that batch. It only decides which of those rows have a file to run. A path that does not contain the latest batch prints `Migration not found` and leaves the schema as it was. The command can still exit 0. Check the columns after each command. Do not edit the `migrations` table.

Run these only when the migration files are in the tree, newest first. `--step` has to be at least the number of migration rows from the newest through the file you are rolling back. One thousand covers this tree. Each command rolls back only the file in that `--path`.

```bash
php artisan migrate:rollback --step=1000 --path=database/migrations/2026_12_06_140000_add_spending_ui_to_users.php --force
php artisan migrate:rollback --step=1000 --path=modules/spending/database/migrations/2026_12_06_120000_add_spending_category_lifecycle.php --force
php artisan migrate:rollback --step=1000 --path=database/migrations/2026_12_06_090000_add_shopping_ui_to_users.php --force
php artisan migrate:rollback --step=1000 --path=modules/shopping/database/migrations/2026_12_05_180000_expand_grocery_departments.php --force
php artisan migrate:rollback --step=1000 --path=modules/shopping/database/migrations/2026_12_05_140000_add_department_catalog.php --force
php artisan migrate:rollback --step=1000 --path=modules/shopping/database/migrations/2026_12_05_130000_unique_shopping_unit_names.php --force
php artisan migrate:rollback --step=1000 --path=modules/shopping/database/migrations/2026_12_05_120000_add_structured_quantity.php --force
```

A checkout that does not contain the files does not perform this rollback. After a real rollback, new structured amounts and the department catalog are gone. Re-running the migrations rebuilds catalog links from aisle rows, not from item strings, and leaves existing quantity text as free text.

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

Expect PHP `8.3.36` or newer, and the `redis` extension. The published invite.6 image does not have that extension. Do not start this image with a production env file.

## Publishing

Not done. Two deliberate paths:

1. **Manual SHA build** — run `build-image` in GitHub Actions. Optional extra tag; never `stable` / `latest` / `dev`.
2. **Version release** — create and push a tag such as `v1.3.0-invite.1`. That triggers `release.yml`.

A future push uses `docker login ghcr.io` with an existing credential, or the workflow's `GITHUB_TOKEN`. Do not write that credential into the repo or into this file.

## After a fork image is what an install runs

`GET /register` is a 302 to `/login`. An existing account can still request an email code with no invitation. A new address without an invitation must not create a user.

On a brand-new empty database, create the first account with `php artisan familywell:bootstrap you@example.com`, then sign in with an email code and finish onboarding. See [SECURITY.md](SECURITY.md).

Returning an install to `ghcr.io/bvdr/familywell:v1.3.0` restores public registration. It does not undo database migrations a newer image already applied. How an install is updated or rolled back is outside this repository.
