# Decisions

Each decision is in force. Rejected options are written down so the next conversation does not repeat them.

Host names, networks, filesystem paths, and deployment steps for a private install are recorded outside this repository. Decisions below keep the product rule and leave those details out.

## D1. The fork is the source of our changes

**Status:** in force.

`origin` is `https://github.com/TimeWizard007/familywell`. Commits we maintain land there, including `fe0b9ddc` (invite-only registration) and later merges.

The producer stays on `upstream` (`https://github.com/bvdr/familywell`) and is read-only. We do not push our changes to `bvdr/familywell`, and we do not keep them as an uncommitted difference on a running install.

**Rejected:** keeping the diff only in chat history. It disappears with the next person, and an image cannot be built from it.

## D2. Producer updates come through upstream

**Status:** in force.

New producer commits are taken with `git fetch upstream` and merged into the fork branch. Conflicts on the sign-in path are resolved so the invitation gate stays. Details: [UPSTREAM.md](UPSTREAM.md).

**Rejected:** copying single files by hand from the producer's GitHub. There is then no record of what we already have, and `fe0b9ddc` is easy to overwrite.

**Rejected:** rebasing a pushed branch on every sync. That requires a force push.

## D3. A running install is not where code is edited

**Status:** in force.

An install runs an image. PHP is not patched there, files are not copied into a container, and `docker exec` is not a release. A release is a new image built from git. How an install is pointed at that image is outside this repository. See [BUILD-RELEASE.md](BUILD-RELEASE.md).

**Rejected:** `docker cp` of a fix into a running container. The next container created from the image drops that fix, with nothing in git.

## D4. A new account requires an invitation

**Status:** in force in the fork code (`fe0b9ddc`). Not present in the producer image `ghcr.io/bvdr/familywell:v1.3.0`.

A new account is created only when the session has a valid, unexpired invitation token of length 48, and the address matches or the token is a share link. The check is `FamilyInviteController::openForEmail()`, called for the email code and for Google/Apple. `GET /register` redirects to `/login`.

**Rejected:** hiding the "Create account" link and stopping there. The endpoint can be called without the button.

**Rejected:** a separate form and a second password mechanism. Sign-in stays native.

**Rejected:** refusing to send a code to an unknown address. That would reveal which addresses already have an account. Refusal happens after the address is proven, and before the row is written.

## D5. Existing accounts sign in without an invitation

**Status:** in force in the fork code.

A user found by email code, by password, by a linked Google or Apple account, or by a matching verified provider address, is signed in before the invitation question arises.

**Rejected:** requiring an invitation on every sign-in. That would lock out the family that already has accounts.

## D6. An email invitation and a share link follow different rules

**Status:** in force. This is the existing `FamilyInvitation` model, not a new system.

An invitation with an address matches only that address, case-insensitively, and is deleted on accept. A share link (`email` null) allows an account at any address and remains until `expires_at`. The role on accept comes from the invitation row. The link created in the application has role `member`.

**Rejected:** treating a share link as a one-time invitation. That would break the current household link.

**Rejected:** allowing accounts only for invitations that have an address. That was rejected on purpose when the implementation was approved.

## D7. Accepting the invitation stays after account creation

**Status:** in force.

`join()` is not called when the user row is created. After "About you", the application returns to the invitation page, and accept attaches the role and the family. Roles and membership are not changed by sign-in itself.

**Rejected:** joining the family automatically inside `User::forceCreate`. That mixes registration with acceptance and makes a failure along the way harder to see.

**Known limit, left on purpose:** someone who has an account from an invitation and does not click accept can create their own family during onboarding. That is not public registration, and it also does not force them into the family that invited them.

## D8. OAuth does not get its own side door

**Status:** in force.

Google and Apple still pass the existing state, nonce, and PKCE checks. Apple's invitation token is restored from the encrypted cookie `apple_oauth`, because a cross-site POST does not carry the session. Without a valid invitation, a new address from the provider does not get an account.

**Rejected:** checking the invitation instead of state, or before the code exchange. That would weaken the existing control or change the provider's error messages.

## D9. Producer image v1.3.0 is the reference, not the target

**Status:** in force until a fork image is released.

`ghcr.io/bvdr/familywell:v1.3.0` cannot refuse public registration. The fork image has not been built or named. A tag that was suggested and not assigned: `v1.3.0-invite.1`.

**Rejected:** building and publishing an image in the same step as the documentation. The description comes first. A release needs its own approval.

## D10. This repository does not record a private install

**Status:** in force.

Host names, networks, filesystem paths, proxy configuration, volumes, backups, and deployment steps stay outside this repository. Do not add them from a server inspection, and do not fill them in from the upstream `docker-compose.yml`. That file is a self-host recipe, not a private install.

The inspection record itself is kept outside this repository.

## D11. First account on an empty install is console-only

**Status:** in force.

HTTP registration stays invite-only even when the database is empty. The first person account is created with `php artisan familywell:bootstrap {email}` when there are no users and no families. That user signs in with an email code and creates the family in native onboarding. Details: [SECURITY.md](SECURITY.md).

**Rejected:** allowing HTTP registration when `users` is empty. That would reopen public signup on every fresh install.

**Rejected:** a temporary registration URL or an env toggle for open registration.

**Rejected:** having the bootstrap command also create a family or print a password. Family creation stays in onboarding; sign-in stays email codes.

## D12. Multi-family creation and switching stay upstream's gap

**Status:** in force (accepted limitation).

Upstream allows a user to belong to more than one family (invitation accept uses `syncWithoutDetaching`) but does not offer creating a second family after the first, or switching the active family in the main web UI. This fork does not implement those features. See [SECURITY.md](SECURITY.md).

## D13. A shopping quantity stays one string, with an optional amount beside it

**Status:** in force on `feature/shopping-improvements`. Not in the producer.

`shopping_items.quantity` remains the nullable text every existing client reads. Three nullable columns sit beside it: `quantity_amount` (a decimal string, never a float), `quantity_unit` (a stable key), and `quantity_mode` (`structured` or null). Null mode is free text. Nothing parses old rows into the new columns.

A save with `quantity_mode=structured` rewrites `quantity` from the amount and the unit's symbol or custom name. A save that sends `quantity` without that mode stores the text and clears the three new columns, so an older client cannot leave an amount that no longer matches the text. A save that does not mention quantity leaves all four columns alone.

Built-in unit keys are the symbols stored in the text (`kg`, `pcs`, and the rest of the set in `Quantity::BUILTIN`). Custom units are family rows in `shopping_units`. The slug does not change when the name does. A rename rewrites the text of structured items that use that slug. Archiving hides the unit from new items. Items that already use it keep the key. There is no hard delete, and no foreign key, because built-in units are not rows.

**Rejected:** parsing "3 zgrzewki" into an amount during the migration. The words are not a reliable amount.

**Rejected:** replacing the text column with numeric columns. Existing clients, MCP, voice, paste, recipes, and inventory all read and write that string.

**Rejected:** a Polish application locale as the way to name a unit. A family types the name they want, and that name is stored as text.

A custom unit name is unique inside one family, not across families. Before compare, the name is trimmed, repeated whitespace becomes one space, the text is stored in NFC, and the comparison key is Unicode-lowercased. The intl extension is required. `Quantity::displayName` throws if intl is missing or NFC returns no string. It does not keep the raw text, so a runtime without intl cannot treat a composed letter and a decomposed letter as two names. The stored `name` keeps the casing of that normalized text. The comparison value is `name_key`. The slug is chosen once and does not change on rename.

A rename locks the unit row, then every structured item that uses that slug, and rewrites those quantity strings before the lock is released. Creating or editing a structured item with a custom unit locks that unit first, then the item row, and writes the quantity string from the name read under the lock. Built-in units have no row to lock. Both paths use that order, so the text and the structured columns stay on the same name.

`shopping_units` has a unique `(family_id, slug)` and a unique `(family_id, name_key)`. `name_key` is not null on a fresh table. Two creates that pass the read check at the same moment still meet the unique index. The request that loses re-reads the row. The item editor asks to reuse an active match and selects it. Shopping settings does not reuse: it returns a validation error. An archived name stays reserved, so restore cannot collide and a second row is not created. A rename onto another unit's name, archived or not, is rejected. Nothing is merged or deleted. A unit that items already use can be archived and restored. There is still no delete route.

A custom name is also rejected when its key is a built-in symbol (`kg`, `pcs`, and the rest of `Quantity::BUILTIN`) or the normalized label of that unit, including "No unit", in any shipped locale. Family names themselves are not translated.

The amount is a decimal string: up to 12 digits, an optional dot, and up to 6 decimal places. The legacy string is at most 60 characters, which is that amount, a space, and a 40-character name. A rename that would push an existing item past 60 is rejected and the old name stays.

The item editor's department control is the family catalog in D14. This decision does not change how a quantity is stored.

If two stored units already share a normalized name, the later row keeps its slug. Its display name is shortened only far enough to append that slug and stay within 40 characters. Structured quantity text that uses the slug is rewritten to the new name. If that text would pass 60 characters, the migration stops and does not leave the old text beside the new name. Rows are not deleted.

Rolling the name migration back drops `name_key` only. Rolling the structured-quantity migration back still drops `shopping_units` and the three item columns. The quantity text remains and is not parsed back into amounts. A database that already applied the name repair keeps the separated display names; dropping `name_key` does not join those rows again. These migrations are unreleased. A checkout that never ran them applies both in order. A database that already ran the first one applies only the second. The supported rollback is newest file first, with those files present: `2026_12_05_140000_add_department_catalog.php`, then `2026_12_05_130000_unique_shopping_unit_names.php`, then `2026_12_05_120000_add_structured_quantity.php`. A checkout that omits the files does not drop the columns.

## D14. A family department catalog, with each shop keeping its own order

**Status:** in force on `feature/shopping-improvements`. Not in the producer.

A department is defined once per family in `shopping_departments`. The slug does not change when the name or icon does. The name is unique in that family after the same normalization as a custom unit: trim, collapse whitespace, NFC, and Unicode lowercase. intl is required, as in D13. The stored name keeps that casing. The comparison value is `name_key`. Two unique indexes, `(family_id, slug)` and `(family_id, name_key)`, reject a second row when two creates pass the read check together. The request that loses re-reads the row. Adding a department to a shop reuses an active match. Shopping settings does not: it returns a validation error. An archived name stays reserved, so restore cannot collide and a second row is not created. There is no delete route and no foreign key.

`shopping_items.department` stays the aisle slug it already was. The migration does not rewrite it, and it does not turn an unknown slug into `other`. A shop's walk order stays in `shopping_aisles`. `catalog_slug` on that row points at the family department. `shopping_shop_departments` stores which family departments a shop uses, and in which order. Two shops can order the same departments differently. A family reorder does not change a shop that already has its own rows.

Identity when reading an existing shop:

- An aisle whose slug, name, and icon still match a starter template links to the one family department for that slug.
- The same slug, the same normalized name, and the same icon in another shop link to that same department.
- The same slug with a different name or icon does not merge and does not overwrite the first definition. The aisle keeps its slug, so items keep their category. A separate department is created with the stable slug `aisle-{id}`. If the name is already taken, the visible name gains the shop, then the row id. That name is not a silent rewrite of the other shop.
- The slug `other` always links to the single fallback department. A custom label already stored on that aisle stays on the aisle. The family fallback cannot be renamed, archived, given another icon, or removed from a shop. Its position can change.
- A shop with no aisle rows keeps the grocery set, in the family's order once those departments exist, and does not inherit another shop's custom departments.
- An item whose slug is on none of the shop's aisles still stores that slug. The list groups it under Other for display only. The editor keeps the current slug selected so a save does not move it.

An item that is on more than one shop stores one slug. The shop in view is the item's own store, otherwise the list's store. Alternative shops use the same rule when that shop is the one on screen: the item groups under the slug when that shop's aisle list contains it, and under Other when it does not. The stored slug does not change.

Archiving hides a department from new picks, from voice and paste choices, from the shop's "also in your family" list, and from automatic sorting. The family page still lists it under archived. An item that already uses it still shows the department, the list still groups it there, and the shop row remains so the walk order does not change. Restore clears the archive flag and keeps the slug. Those surfaces agree: archived means not offered for a new choice, and still visible where the assignment already exists.

A family rename locks the department row, then updates aisle labels whose `catalog_slug` matches and whose name is still the previous family name. That is the inherited label. A shop aisle whose name already differs is an explicit override and is left alone. An icon change follows the same rule for the icon. `shopping_shop_departments` is rebuilt from the aisle rows' `catalog_slug` when a shop is reordered, a template is applied, or an aisle is removed. Applying a template replaces that shop's aisle rows and shop links. It does not delete family departments or rewrite item slugs. A family reorder changes only `shopping_departments.position`.

Automatic sorting still runs only for items whose department is `other`, and only to a slug in that shop's current aisle list. The MCP payload field stays `aisle`. Clients still read and write the department string. An unknown slug is still accepted.

Rolling this migration back drops `shopping_departments`, `shopping_shop_departments`, and `catalog_slug`. It does not change `shopping_items.department` or delete `shopping_aisles`. The links are not reconstructed from the item strings. Applying a shop template still replaces that shop's aisle rows and does not delete family departments. The quantity migrations are separate. A checkout that never ran this file applies it after them. Taking a producer tree that omits the file does not remove tables that were already created.

**Rejected:** treating the same legacy slug in two shops as one department when the name or icon differs. Items would change category or two definitions would be merged.

**Rejected:** rewriting stored item slugs to `other` when a shop has no matching aisle. That is a display fallback, not a stored value.

**Rejected:** a Polish application locale as the way to name a department. A family types the name. The nine shipped locales translate the surrounding labels only.
