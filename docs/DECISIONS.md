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

**Status:** in force. The extra built-in units are on `feature/shopping-catalog-p7` and are not tagged. Not in the producer.

`shopping_items.quantity` remains the nullable text every existing client reads. Three nullable columns sit beside it: `quantity_amount` (a decimal string, never a float), `quantity_unit` (a stable key), and `quantity_mode` (`structured` or null). Null mode is free text. Nothing parses old rows into the new columns.

A save with `quantity_mode=structured` rewrites `quantity` from the amount and the unit's symbol or custom name. A save that sends `quantity` without that mode stores the text and clears the three new columns, so an older client cannot leave an amount that no longer matches the text. A save that does not mention quantity leaves all four columns alone.

Built-in unit keys are the symbols stored in the text (`kg`, `pcs`, and the rest of the set in `Quantity::BUILTIN`). The set is `pcs`, `pkg`, `multipack`, `kg`, `g`, `l`, `ml`, `bottle`, `can`, `jar`, `carton`, `bunch`, `roll`, `pair`, `bag`, `sachet`, `tray`, `tube`, `set`, and `portion`. `multipack` stays the built-in for a multipack. There is no second crate unit. Custom units are family rows in `shopping_units`. The slug does not change when the name does. A rename rewrites the text of structured items that use that slug. Archiving hides the unit from new items. Items that already use it keep the key. There is no hard delete, and no foreign key, because built-in units are not rows.

A custom row that already uses the name of one of those built-in units is left in place. A later create of that name is rejected, because the shipped label is reserved. An item that already stores the custom slug still saves with it. The item editor hides that custom row from a new pick unless the item already uses it. New picks of the built-in use the built-in key.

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

**Status:** in force. The grocery expansion is on `feature/shopping-catalog-p7` and is not tagged. Not in the producer.

A department is defined once per family in `shopping_departments`. The grocery starter set has nineteen departments, in walk order: Fruit & Vegetables, Dairy & Eggs, Bakery, Meat & Cold Cuts, Fish & Seafood, Dry Goods, Canned & Preserved Foods, Ready Meals, Spices & Sauces, Sweets & Snacks, Beverages, Coffee & Tea, Frozen Foods, Baby & Children, Personal Care & Cosmetics, Household Cleaning, Household Supplies, Pet Supplies, and Other. Their slugs are `produce`, `dairy`, `bakery`, `meat`, `fish`, `pantry`, `canned`, `ready`, `spices`, `sweets`, `beverages`, `coffee`, `frozen`, `baby`, `personal-care`, `household`, `supplies`, `pet`, and `other`. Pharmacy and bricolage templates are unchanged. The slug does not change when the name or icon does. The name is unique in that family after the same normalization as a custom unit: trim, collapse whitespace, NFC, and Unicode lowercase. intl is required, as in D13. The stored name keeps that casing. The comparison value is `name_key`. Two unique indexes, `(family_id, slug)` and `(family_id, name_key)`, reject a second row when two creates pass the read check together. The request that loses re-reads the row. Adding a department to a shop reuses an active match. Shopping settings does not: it returns a validation error. An archived name stays reserved, so restore cannot collide and a second row is not created. There is no delete route and no foreign key.

`shopping_items.department` stays the aisle slug it already was. The migration does not rewrite it, and it does not turn an unknown slug into `other`. A shop's walk order stays in `shopping_aisles`. `catalog_slug` on that row points at the family department. `shopping_shop_departments` stores which family departments a shop uses, and in which order. Two shops can order the same departments differently. A family reorder does not change a shop that already has its own rows.

Identity when reading an existing shop:

- An aisle whose slug and icon match a starter template, and whose name is that template's current English or an older English name for the same slug, links to the one family department for that slug. Older English names (`Produce`, `Pantry`, `Meat`, `Frozen`, `Household`, `Baby`, `Personal care`) still display with the current translation. A name the family typed does not.
- The same slug, the same normalized name, and the same icon in another shop link to that same department.
- The same slug with a different name or icon does not merge and does not overwrite the first definition. The aisle keeps its slug, so items keep their category. A separate department is created with the stable slug `aisle-{id}`. If the name is already taken, the visible name gains the shop, then the row id. That name is not a silent rewrite of the other shop.
- The slug `other` always links to the single fallback department. A custom label already stored on that aisle stays on the aisle. The family fallback cannot be renamed, archived, given another icon, or removed from a shop. Its position can change.
- A shop with no aisle rows keeps the grocery set, in the family's order once those departments exist, and does not inherit another shop's custom departments.
- An item whose slug is on none of the shop's aisles still stores that slug. The list groups it under Other for display only. The editor keeps the current slug selected so a save does not move it.

An item that is on more than one shop stores one slug. The shop in view is the item's own store, otherwise the list's store. Alternative shops use the same rule when that shop is the one on screen: the item groups under the slug when that shop's aisle list contains it, and under Other when it does not. The stored slug does not change.

Archiving hides a department from new picks, from voice and paste choices, from the shop's "also in your family" list, and from automatic sorting. The family page still lists it under archived. An item that already uses it still shows the department, the list still groups it there, and the shop row remains so the walk order does not change. Restore clears the archive flag and keeps the slug. Those surfaces agree: archived means not offered for a new choice, and still visible where the assignment already exists.

A family rename locks the department row, then updates aisle labels whose `catalog_slug` matches and whose name is still the previous family name. That is the inherited label. A shop aisle whose name already differs is an explicit override and is left alone. An icon change follows the same rule for the icon. `shopping_shop_departments` is rebuilt from the aisle rows' `catalog_slug` when a shop is reordered, a template is applied, or an aisle is removed. Applying a template replaces that shop's aisle rows and shop links. It does not delete family departments or rewrite item slugs. A family reorder changes only `shopping_departments.position`.

Automatic sorting still runs only for items whose department is `other`, and only to a slug in that shop's current aisle list. The MCP payload field stays `aisle`. Clients still read and write the department string. An unknown slug is still accepted.

`2026_12_05_180000_expand_grocery_departments.php` adds any grocery department a family does not already have. It does not rewrite a stored name, icon, position, archive flag, item slug, or shop aisle. Slugs that already mean this category even after a rename (`produce`, `dairy`, `bakery`, `pantry`, `household`, `frozen`, `meat`, `beverages`, `other`, `baby`, `personal-care`) are reused. A new slug such as `fish` is reused only when the row's normalized name is the canonical English or an older English name for that category. A slug that already means something else is left alone, and the category is inserted with the next free slug (`fish-2`, then `fish-3`). An equivalent row that is archived is reused and is not made active again. Rows are not merged and are not deleted. A shop that already has aisle rows keeps that walk order. A shop with no aisle rows shows the expanded grocery set. New rows are appended after the family's current highest position, so Other can stay where the family left it. The item editor lists the family's departments in the viewer's alphabetical order, with Other last, and creates a department from the search box without dropping the item draft. Only one selector in that editor is open at a time. A pharmacy aisle stored as Household, Baby, or Personal care keeps that meaning. It is not shown as the grocery expansion, and applying the catalog does not rewrite that aisle into the grocery English. A bricolage aisle keeps its own label. A name the family typed is left as stored.

Rolling `2026_12_05_180000_expand_grocery_departments.php` back does nothing. Inserted departments are not removed, because the family may have renamed, archived, or assigned them. Rolling `2026_12_05_140000_add_department_catalog.php` back drops `shopping_departments`, `shopping_shop_departments`, and `catalog_slug`. It does not change `shopping_items.department` or delete `shopping_aisles`. The links are not reconstructed from the item strings. Applying a shop template still replaces that shop's aisle rows and does not delete family departments. The quantity migrations are separate. A checkout that never ran these files applies them after the quantity migrations. Taking a producer tree that omits the files does not remove tables that were already created.

**Rejected:** treating the same legacy slug in two shops as one department when the name or icon differs. Items would change category or two definitions would be merged.

**Rejected:** rewriting stored item slugs to `other` when a shop has no matching aisle. That is a display fallback, not a stored value.

**Rejected:** a Polish application locale as the way to name a department. A family types the name. The nine shipped locales translate the surrounding labels only.

## D15. Shopping list layout, grouping, and confirmations belong to the person

Each person chooses a list or tile layout and one of four ways to arrange items still to buy: name, shop, department, or shop order. Shop order keeps the family's existing aisle, A–Z, or added order, including a shop's walk. Name, shop, and department sort by the label on screen. An item with several shops appears once, under its primary shop. The other shops stay on the row. An item with no shop stays visible. Purchased items stay in their own section, newest `bought_at` first, then item id, and a missing timestamp stays last. Restoring an item clears `bought_at`. Buying it again sets a new one. A second request to buy an item that is already bought does not change that timestamp.

The plus and minus buttons send only `quantity_step` of 1 or -1. The server locks the item and steps the stored quantity with the same rules as the editor. Two devices that both read the same amount therefore both count. A phrase that is not a number is left unchanged and the buttons are disabled. The editor still saves the whole quantity.

Confirming a purchase and confirming a restoration are separate, and both start off. When one is on, the dialog names the product and the action, and cancel changes nothing. The request sends `bought: true` or `bought: false`. It does not toggle. The API and MCP still accept an empty body as a toggle.

These choices live in `users.shopping_ui`. Null means list, shop order, and both confirmations off. A save locks the user and writes only the fields that were sent. One person's row does not change another's. The family sort and the list sort stay where they are. `2026_12_06_090000_add_shopping_ui_to_users.php` adds the column. Rolling it back drops the column and the saved choices. They are not reconstructed.

**Rejected:** keeping these choices only in the browser. A person who opens the list on another device would see a different layout.

**Rejected:** letting the client send the next quantity string for the row buttons. Two devices that both read "1" would both write "2".

## D16. A spending category is archived, not deleted

A family can add an expense category with a name, an icon, and a colour from the existing palette. The name is trimmed, repeated spaces are collapsed, and it is stored in Unicode NFC. The casing the person typed is kept. A second category in the same family cannot use the same name after Unicode case folding, including a category that is archived. The message points at restore. The key does not change when the name, icon, or colour changes, so older expenses stay on that category and the monthly total stays one number.

Archiving is the way to retire a custom category. It stays on the expenses that already use it, in the monthly totals, and in the category drill-down. It is not offered for a new expense. Saving another field on an expense that already uses it does not clear the category. Restore uses the same row and the same key. Built-in categories, including Other, cannot be archived or restyled.

`DELETE /m/spending/categories/{id}` now archives a custom category. It does not delete the row and it does not move expenses to Other. A built-in category is refused. A member who cannot manage the family is refused. Another family's id is not found.

`2026_12_06_120000_add_spending_category_lifecycle.php` adds `name_key` and `archived_at`. When existing names in one family fold to the same key, the earliest row keeps its stored name and each later row gets a suffix that fits in 40 characters. Nothing is merged or deleted. Expense keys are not rewritten. If no unique suffix fits, the migration stops. Rolling it back drops `name_key` and `archived_at`. A name that received a suffix stays suffixed. Archive state is not reconstructed.

Shopping departments and spending categories stay separate. A custom name is not translated.

**Rejected:** deleting a category that expenses still use, or moving those expenses to Other.

**Rejected:** merging two categories that only look the same after normalization.

## D17. The spending list mode belongs to one person

The expenses list stays chronological unless that person chooses categories. Category groups cover the current family month and the expenses that count in the monthly total. Each group shows the name, icon, colour, count, and the sum of those rows in the reporting currency. Alphabetical order uses the viewer's locale. Amount order is highest first, then the name, then the key. Expenses inside a group are newest first, then the higher id. An empty category is not shown. Opening or closing a group is not saved.

The choice is `users.spending_ui`. Null means chronological and A to Z. Another person in the family keeps their own choice. `database/migrations/2026_12_06_140000_add_spending_ui_to_users.php` adds that nullable column. Rolling it back drops the column. The saved choice is not reconstructed.

Category settings show one short row: the current icon, colour, and name, plus edit and archive. The icon and colour lists open only in the add or edit dialog. Restore stays on an archived row. A member who cannot manage the family does not see those actions and is refused if they call the endpoints. They can still pick an active category on an expense.

A create, rename, archive, or restore locks the family row before it checks the name. Locking only the category rows does nothing when the family has none yet. If the unique index still rejects the write, the response is the same validation error as a duplicate name.

On the monthly report, each category row includes its expense count. Those amounts use the same per-expense conversion as that page's total, so they add up. A total that is not positive does not show a percentage. An expense amount must be greater than zero, so a refund is not stored as a negative row. The month total and the category rows follow D18.

**Rejected:** a second reporting table, a second currency conversion, or saving whether each category group is open.

## D18. A monthly total is the sum of each converted expense

The reporting total for one scope is a sum of integer minor units. Each expense keeps the amount and currency that were entered, and it keeps its stored base amount. That base amount is converted once with the existing converter, which rounds that one product to an integer. Those integers are added. For the same scope, the month total, the category subtotals, the shop subtotals, the analytics total, the category drill-down, and the spending summary all use that sum.

The same scope means the same family, the same month or period, the same reporting currency, the same visible lists, the same permissions, and the same filters. A different scope can have a different total.

The chronological expense list still returns at most 200 rows. Category totals do not use that list. They are computed for every expense that counts in the month. Opening a category loads 50 expenses at a time. The next page does not change the total. A filtered analytics drill-down does the same. The category and shop breakdown on analytics stays complete while a filter is on, so the rows can still be switched. The headline total then matches the selected row and the expenses in that filter.

A list's all-time card still converts the sum of that list's base amounts once. That is not the monthly scope. It can differ by a cent from adding each converted expense.

Before this rule, the month card summed each list's base amount and converted once. Three expenses of one cent at a rate of 1.4 became 4 on that card and 3 when each expense was converted. Both are now 3.

If a rate cannot be loaded, the existing converter uses one-to-one and records the failure. The expense stays in the total. It is not left out, and its stored amount is not changed. The monthly page does not say that a rate was missing, so that total can look like a converted total. A warning on that page is deferred and is not part of this release.

**Rejected:** raising the 200-row list until it happens to cover a large month.

**Rejected:** sending every expense in the month to the browser so the page can add them up.

**Rejected:** changing the converter, or rewriting stored amounts, to hide a one-cent difference.
