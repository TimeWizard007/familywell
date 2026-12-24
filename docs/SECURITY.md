# Security and access

Describes the mechanism in the fork at `b4cc97ca` (invitation commit `fe0b9ddc`, plus the later calendar merge). Hosting, a reverse proxy, and where data files live are outside this repository.

## Model

One application, people accounts, and families.

- An account (`users`) signs in to the application.
- A family (`families`) holds the data. Membership is a pivot row, with the role from the invitation.
- Roles in `App\Models\Family`: `admin`, `member`, `teen`.
- A new account does not pick its role. The role is applied only when the invitation is accepted, from `family_invitations.role`.

Sign-in stays native: a Laravel session, an email code, and Google and Apple as OAuth/OIDC. There is no second sign-in mechanism.

## Who can create an account

Over HTTP, a new account is created in only two places:

- `AuthenticatedSessionController::verifyCode()`, after a correct email code, through `User::forceCreate`,
- `SocialLogin::signIn()`, after a successful Google or Apple sign-in, through `new User`.

Both call `FamilyInviteController::openForEmail()` before they write the row. The check runs in the application. Hiding a button is not the control. An empty database does not open HTTP registration.

### First account on a new install

HTTP registration stays invite-only. On a completely empty install (no users and no families), create the first account from the application console:

```bash
php artisan familywell:bootstrap you@example.com
```

That command:

- normalizes and validates the address,
- creates one verified user with no name and no family (same shape as an email-code registration),
- refuses to run if any user or family already exists, or if another bootstrap is in progress,
- refuses to run if the cache store cannot provide a shared atomic lock (default `CACHE_STORE=database` uses the `cache_locks` table; `redis` also works; the `null` store does not),
- does not create a family, does not grant platform admin, and does not print a password or token.

Sign in with an email code for that address, finish **About you**, then create the family in onboarding. After that, invite others with the normal family invitation or share link.

`openForEmail()` allows account creation only when:

- the session has an `invite_token` of length 48,
- a `FamilyInvitation` row exists for that token,
- `expires_at` is not in the past,
- the row still exists (an invitation sent to an address is deleted on accept, so a deleted row does nothing),
- the invitation address matches the proven address case-insensitively, or the invitation has no address (a share link).

An existing account skips this check. The same email code, the same Google account (linked account or verified address), and the same Apple account sign in a person who is already in `users`.

`GET /register` returns a `302` to `/login`. A guest who opens a protected page also lands on `/login` (`bootstrap/app.php`). A guest invitation stores `invite_token` and continues to `/login`, not to a separate registration form.

## Email invitation and share link

| | Invitation to an address | Share link |
|---|---|---|
| `email` column | the person's address | `null` |
| Who can create an account | only that address, case-insensitive | any address, until the link expires |
| After accept | the row is deleted | the row stays and can accept another person |
| Role | the role the inviter chose | in the link code: `member` (`FamilyInviteController::link`) |
| Lifetime | 7 days from send or refresh, column `expires_at` | renewed for 7 days each time the link is shown |

Both types use the same 48-character token (`Str::random(48)` when the row is created) and the same page `GET /invite/{token}`.

Accepting an invitation does not happen at account creation. After the "About you" step the application returns to the invitation page. `POST /invite/{token}` calls `join()`: it attaches the user with the invitation role, sets the active family, and clears `invite_token`. The invitation work did not change that.

A person who created an account from a valid invitation and never accepted it can still create their own family during onboarding. That is existing onboarding behaviour, not a hole in the account-creation gate. Closing that path was not implemented.

## Email code

`POST /auth/code` sends a code to an address that is not in the database yet. The account is refused only after a correct code. Sending the code does not reveal whether the address already has an account.

The code is single-use (`EmailCode::check` deletes it on success). When the invitation is wrong, no account is created, the session stays a guest, and the address in the session (`auth.code_email`) stays so the code form does not disappear. Those digits cannot be used again. A new code has to be requested.

`POST /login/password` signs in an existing account only. It does not create a user. The code describes it as a temporary entrance for store reviewers.

## Google and Apple

`App\Support\Auth\SocialLogin` was not replaced with another protocol.

Order in `signIn()`:

1. An empty `sub` ends the attempt.
2. An existing `social_accounts` link signs that account in, with no invitation.
3. An empty or unverified address from the provider ends the attempt and does not create an account.
4. An existing user with that address is linked and signed in, with no invitation.
5. Only the absence of a user requires a valid invitation.

Google keeps `state` and PKCE in the session. Apple returns with a cross-site POST, so `state`, `nonce`, `url.intended`, and `invite_token` travel in the encrypted cookie `apple_oauth`. `appleIdentity()` writes the token back into the session before the new-account decision. A callback without a valid state, nonce, or PKCE never reaches user creation. The invitation check does not skip that.

The Apple cookie is encrypted by `EncryptCookies`. An invitation token cannot be written into it without the application key.

An Apple "Hide My Email" address does not match an invitation sent to a different address. A share link, or a code sent to the invited address, still works.

## Other entrances that do not create an account

- `GET /demo` signs in the existing owner of the demo family. It does not insert a `users` row.
- `POST /oauth/register` registers an MCP client, not a person.
- User admin routes in `routes/admin.php` are reads.
- The demo seeder and test factories are not endpoints.

`php artisan familywell:bootstrap` is the only non-HTTP path that inserts a person account, and only on an empty install.

## Known upstream limitations (multi-family)

These are product limits in upstream FamilyWell, not introduced by invite-only registration:

- A person can belong to more than one family in the data model (accepting another invitation attaches another membership).
- The web app has no UI to create a second family once the person already belongs to one (onboarding refuses).
- The web app has no UI to switch the active family; `active_family_id` is set on sign-in, invitation accept, or family creation during onboarding.

This fork does not add multi-family creation or switching.

## Shopping units

A custom shopping unit is a row in `shopping_units`, stamped with `family_id` through `BelongsToFamily`. The add and edit endpoints also reject a unit whose `family_id` is not the active family, because route binding runs before that scope is applied. An item can store only a built-in unit key or a slug from its own family. Another family's slug is rejected. Names are unique per family after NFC and Unicode case-folding, including while archived, and the same name in another family is a different row. Normalization fails if the intl extension is missing. Archiving a unit does not move it to another family and does not remove it from items that already use it. There is no delete endpoint, so a unit that items reference cannot be removed.

The quantity text and the optional amount are the same family's item. They follow the list's existing share role: someone who can edit the list can edit the item. No new role is introduced.

## Shopping departments

A family department is a row in `shopping_departments`, stamped with `family_id` through `BelongsToFamily`. The update endpoint also rejects a department whose `family_id` is not the active family, because route binding runs before that scope is applied. Names are unique per family after Unicode case-folding, including while archived. The same name in another family is a different row. Expanding the grocery catalog writes only that family's missing rows. Shop aisle routes keep the same family check they already had. `users.shopping_ui` is written only for the signed-in user. A save locks that row and changes only the fields in the request. It does not read or write another member's preferences. A quantity step locks the item and still requires access to that item's list.

A spending category belongs to one family through `BelongsToFamily`. Creating, renaming, recoloring, archiving, and restoring require the same family-admin check the settings page already used. A built-in category cannot be archived or restyled. `DELETE /m/spending/categories/{id}` archives a custom category and does not delete the row. A new expense cannot use an archived key. An expense that already uses it can still be saved. The name, icon, and colour are validated. The icon must be a lucide key. The colour must be one of the palette hex values. Another family's category id is not found, and its key cannot be stored on this family's expense. A create, rename, archive, or restore locks the family row and rejects a normalized duplicate, including an archived name. A unique-index clash returns that same validation error. The spending list mode is stored on the user and is not shared with the rest of the family. The month total and the paged expenses for a category use the same visible lists as the spending overview. A private list another member cannot open is absent from both. An item save that says the quantity was not edited does not write the quantity. A caller that omits that flag and sends a quantity is still setting it.

Archiving a department does not move it to another family and does not change the slug stored on an item. There is no delete endpoint, so a department that items or shop aisles reference cannot be removed. The fallback slug `other` cannot be renamed, archived, or removed from a shop. Someone who can edit a list can still set an item's department string, including a slug the catalog does not know. That string is not looked up in another family's catalog.

## Network

This file does not describe a hosting network or a reverse proxy. The upstream Compose file in this repository publishes Postgres and Redis on `127.0.0.1` only. That is the self-host recipe, not a statement about any other install.

## Secrets

The repository has no production passwords. Google keys, Apple keys, mail settings, and `APP_KEY` are environment variables or `storage/app.key` on the application's storage. The full list of names is in `docs/configuration.md`. Values from a running install are not copied here.

`.env`, `storage/app.key`, the Apple key, and a GHCR token do not go into git.

Source and image security gates are described in [security/SECURITY-GATES.md](../security/SECURITY-GATES.md).
