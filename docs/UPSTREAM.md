# Taking producer changes

The source of truth for our changes is `origin`. The producer is read-only, on the `upstream` remote. Push to `upstream` is disabled.

A merge is not deployed by editing containers. A merge ends as code on a branch. Building an image is described in [BUILD-RELEASE.md](BUILD-RELEASE.md). Changing a running install is outside this repository.

## Conditions

- A clean tree: `git status` with no local changes, or a commit made on purpose.
- The branch that receives upstream. Today that is `work/invite-only-registration`. The release branch is TBD.
- `git remote -v` shows:
  - `origin` → `https://github.com/TimeWizard007/familywell.git`
  - `upstream` → `https://github.com/bvdr/familywell.git` (push `DISABLED`)

The producer branch used by its workflows is `main`. A release tag, for example `v1.3.0`, points at a specific image commit. Day-to-day sync uses `upstream/main`, unless a tag is chosen on purpose.

## Fetch

```bash
git fetch upstream --tags
git fetch origin
git status
git log --oneline HEAD..upstream/main
```

The last command lists producer commits we do not have yet. `fetch` alone does not change files.

## Bring the changes in

```bash
git checkout work/invite-only-registration
git merge upstream/main
```

Merge, not rebase, while the branch is pushed to `origin`. A rebase rewrites `fe0b9ddc` and forces a force push. A force push to the fork's `main`, if that branch is created later, is a separate decision. It is not part of this procedure.

Conflicts are resolved in the working tree. After the merge:

```bash
git diff --stat HEAD~1
git status
```

Tests, before any image exists. On a machine with PHP 8.4 and dependencies, as in `.github/workflows/tests.yml`:

```bash
./vendor/bin/pest --compact tests/Feature/Auth tests/Feature/Family/FamilyManagementTest.php
```

A workstation without PHP is not a reason to skip tests. Run them in a clean development container or in the fork's GitHub Actions. Do not run Pest against a production install.

## Conflicts to expect

The most likely files, because that is where `fe0b9ddc` changed them:

- `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- `app/Http/Controllers/FamilyInviteController.php`
- `app/Support/Auth/SocialLogin.php`
- `bootstrap/app.php`
- `routes/web.php` (comment on the invitation route)
- `lang/*/auth.json` (key `invite_required`)
- `resources/changelog.json`
- tests under `tests/Feature/Auth/` and `tests/Pest.php`

Shopping quantities are a fork change (see [DECISIONS.md](DECISIONS.md) D13). The family department catalog is D14. A producer merge can also conflict in:

- `modules/shopping/ShoppingItem.php`, `ShoppingAisle.php`, `ShoppingController.php`, `ShoppingServiceProvider.php`, `AisleGuesser.php`, `Quantity.php`, `ShoppingUnit.php`, `DepartmentCatalog.php`, `ShoppingDepartment.php`, `ShoppingShopDepartment.php`, `StoreTemplates.php`, `ShoppingUi.php`, `resources/js/lib/shopping-view.ts`, `resources/js/components/shopping/item-card.tsx`, `buy-confirm.tsx`, `view-bar.tsx`
- `modules/spending/SpendCategory.php`, `SpendingController.php`, `SpendingUi.php`, `SpendEvent.php`, `MonthToDate.php`, `GuestSpendController.php`, `Mcp/Summary.php`, `Mcp/UpdateExpense.php`, `SpendingServiceProvider.php`, `Mcp/ListCategories.php`, `resources/js/pages/spending/settings.tsx`, `resources/js/pages/spending/events.tsx`, `resources/js/pages/spending/analytics.tsx`, `resources/js/lib/spending-view.ts`, `resources/js/components/spending/category-create-dialog.tsx`, `database/migrations/2026_12_06_090000_add_shopping_ui_to_users.php`, `database/migrations/2026_12_06_140000_add_spending_ui_to_users.php`, `modules/spending/database/migrations/2026_12_06_120000_add_spending_category_lifecycle.php`
- `modules/shopping/Mcp/AddItem.php`, `UpdateItem.php`, `ShoppingData.php`
- `modules/shopping/database/migrations/` and `modules/spending/database/migrations/` (the quantity, department, and category migrations are additive; do not drop them to take the producer's copy of the folder)
- `resources/js/lib/shopping.ts`, `resources/js/lib/categories.ts`, `resources/js/pages/shopping/list.tsx`, `resources/js/pages/shopping/shop.tsx`, `resources/js/pages/shopping/settings.tsx`, `resources/js/pages/shopping/units.tsx`, `resources/js/pages/shopping/departments.tsx`, `resources/js/pages/shopping/shop-aisles.tsx`
- `resources/js/components/shopping/quantity-stepper.tsx`, `quantity-editor.tsx`, `department-chips.tsx`, `resources/js/components/aisle-editor.tsx`, `resources/js/components/picker.tsx`, `resources/js/components/icon-picker.tsx`
- `lang/*/shopping.json`, `lang/*/spending.json`
- `tests/Feature/Shopping/`, `tests/Feature/Spending/`, `tests/Viewports/viewports.spec.ts`
- `Dockerfile` (keep the `redis` extension; `REDIS_CLIENT` is `phpredis` and Predis is not installed)
- `database/seeders/DemoSeeder.php` (one demo custom unit, and the grocery departments)

Keep the legacy `quantity` string, the rule that an older client clears structured fields, family-scoped custom units, NFC via intl, and the unique normalized name. Keep the unit-then-item lock when a custom unit is renamed or written onto a structured item. Keep `shopping_items.department` as the aisle slug, `shopping_aisles` as the shop walk order, and the family catalog beside them. A shop label that still equals the family name is inherited; a label the shop already changed is an override. Do not take a producer version of those files that deletes the new columns or treats two shops' same slug as one department.

On a conflict, keep our gate:

- a new account only through `FamilyInviteController::openForEmail()`,
- an existing account signs in without an invitation,
- Google and Apple keep the `state`, nonce, and PKCE checks,
- `join()` still applies the role from the invitation and deletes only an invitation that has an address,
- `GET /register` stays a redirect to `/login`.

Do not take the producer copy of these files blindly. The producer opens public registration again, because there a new account is created immediately after the code or after OAuth.

Merge `resources/changelog.json` so our entry and the new producer entries both remain. Newest date first. If both sides added an entry on the same day, there is one version object with a combined list. The product limit is three entries in `items`. Anything beyond that goes to `fixes` or to the next number. `tests/Feature/ChangelogTest.php` checks the shape.

A conflict in `docker-compose.yml` or `Dockerfile` is resolved in favour of the producer's security fix (PHP base, database ports bound to localhost, container start), as long as it does not break the image contract. That Compose file is the upstream self-host recipe. It is not a description of a private install.

## After a clean merge

```bash
git push origin work/invite-only-registration
```

A push to `origin` stores the code. It does not update a running install and it does not publish an image.

Anything after that is separate: building a fork image and choosing a tag, as in [BUILD-RELEASE.md](BUILD-RELEASE.md). Changing a running install is outside this repository. Until a fork image exists, an install that still runs `ghcr.io/bvdr/familywell:v1.3.0` does not have invite-only registration.

## When the merge is wrong

If the merge was not pushed:

```bash
git merge --abort
```

If the merge commit is local, not pushed, and nobody else has moved the branch:

```bash
git reset --hard ORIG_HEAD
```

`ORIG_HEAD` is the state before the last merge. Do not use `reset --hard` on a branch that is already on `origin` without a separate approval.

If the bad merge is already on `origin`, this procedure does not force-push. Revert it with an ordinary reverse commit (`git revert -m 1 <merge-commit>`) and push that commit.

A running install is unaffected until an image from that merge is released. Rollback of a running install is outside this repository. A git reset on a server is not that rollback.
