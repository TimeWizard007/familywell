# FamilyWell — private distribution

These files sit beside the upstream product docs. `docs/self-hosting.md`, `docs/configuration.md`, `docs/mcp.md`, `docs/modules.md`, `docs/analytics.md`, `docs/primitives-and-plugins.md`, and `docs/design/tokens.md` come from upstream and describe `bvdr/familywell`. The files listed below describe this fork and how we keep it.

No secrets, tokens, or passwords are stored here. Host names, networks, filesystem paths, proxy configuration, volumes, backups, and deployment steps are not stored here either.

## Purpose

This fork maintains FamilyWell for one household.

Changes we maintain live in the fork. A running install is not where those changes are written. An image is built from the repository. An install only runs an image.

## Scope

In scope for this distribution:

- native FamilyWell sign-in (email code, and for an existing account the reviewer password that the code already describes),
- Google and Apple as extra identity providers,
- a new account only with a valid family invitation (HTTP),
- first account on an empty install via `php artisan familywell:bootstrap {email}` (see [SECURITY.md](SECURITY.md)),
- taking producer changes through `upstream` and merging them into the fork on purpose.

Out of scope until a separate approval:

- editing a running install as the way to ship code,
- publishing an image, or changing the image a running install uses, as part of writing documentation,
- putting host, network, or proxy details into this repository.

## Versions

Three numberings. They are not the same thing.

| Name | Confirmed value | Meaning |
|---|---|---|
| Producer baseline | git `8d9bb3a`, image `ghcr.io/bvdr/familywell:v1.3.0` | Producer tag. It does not contain invite-only registration. |
| Fork, invite-only registration | git `fe0b9ddc` | Commit `feat(auth): require invitation for new accounts`. |
| Fork, branch tip | `work/invite-only-registration` at `b4cc97ca` | Merge of upstream calendar fixes after the invitation commit. |
| In-app "What's new" | `resources/changelog.json`, version `1.14`, date `2026-11-29` | Number shown to the family in settings. Not an image tag. |
| Our distribution image | TBD | Not built and not published. |

`ghcr.io/bvdr/familywell:v1.3.0` does not contain our changes. An install that runs that tag does not have invite-only registration.

## Repositories

| Remote | URL | Role |
|---|---|---|
| `origin` | `https://github.com/TimeWizard007/familywell` | Source of the changes we maintain. Push goes only here. |
| `upstream` | `https://github.com/bvdr/familywell` | Producer code. Fetch is allowed. Push to this remote is disabled (`git remote -v` shows `DISABLED`). |

Working branch: `work/invite-only-registration`.

On this fork, `tests.yml`, `lint.yml`, and `security.yml` run on push and pull request to `main` and `dev`. Image publication is deliberate only: `build-image.yml` is manual (`workflow_dispatch`), and `release.yml` runs on version tags such as `v1.3.0-invite.1`. Both publication workflows validate the revision before any registry push. Ordinary branch pushes do not publish an image. There is no DigitalOcean deploy workflow. The release branch for our distribution is TBD. See [BUILD-RELEASE.md](BUILD-RELEASE.md) and [../security/SECURITY-GATES.md](../security/SECURITY-GATES.md).

## Where to look next

| Question | Document |
|---|---|
| How to build and tag our own image | [BUILD-RELEASE.md](BUILD-RELEASE.md) |
| Sign-in, invitations, access | [SECURITY.md](SECURITY.md) |
| Taking producer changes | [UPSTREAM.md](UPSTREAM.md) |
| Why it is this way | [DECISIONS.md](DECISIONS.md) |
| Product environment variables | [configuration.md](configuration.md) |
| Installing the producer image | [self-hosting.md](self-hosting.md) |

## Shopping quantities

This fork keeps a shopping item's quantity as one text string and adds an optional amount and unit beside it. Old rows are not parsed. Custom units belong to one family. A name is unique inside that family after NFC and Unicode case folding, and the intl extension is required. Built-in units also include bag, sachet, tray, tube, set, and portion. A custom unit that already uses one of those names is kept. The contract is [DECISIONS.md](DECISIONS.md) D13. The producer does not have these columns.

## Shopping departments

A department belongs to the family: one name, one icon, one stable slug. The grocery catalog has nineteen departments. An existing family keeps its current rows and gains only the ones it does not already have. Each shop still has its own walk order and its own set of departments. A shop aisle that still shows the family name inherits a family rename. A shop aisle whose name was already changed keeps that label. An item keeps the aisle slug it already stored. The same slug in two shops is one department only when the stored name and icon also match. The contract is [DECISIONS.md](DECISIONS.md) D14. List or tile layout, grouping, and the two purchase confirmations belong to the person (D15). The producer keeps departments only as per-shop aisle rows.

## Spending categories

A family can add an expense category, name it, pick an icon and a colour, and archive it. The category key does not change, so older expenses stay in the monthly total. Archive does not delete those expenses or move them to Other. Settings shows a short row and opens the icon and colour choices only while adding or editing. The expenses list can stay chronological or group this month by category. That choice belongs to one person. The month total includes every expense that counts, and the category amounts add up to it. The contract is [DECISIONS.md](DECISIONS.md) D16, D17, and D18. Shopping departments are separate.

## Known upstream limitations

Creating a second family from the web app, and switching the active family in the web UI, are not implemented upstream. Membership in more than one family is possible through invitations. Details: [SECURITY.md](SECURITY.md) and [DECISIONS.md](DECISIONS.md).

## What this document does not confirm

- Tag and digest of a fork image that would replace the producer `v1.3.0` tag: TBD. Not built and not published.
