# Modules

FamilyWell keeps its **core** small (families, members, auth, sharing, realtime, the module system itself) and puts every feature in a **module**, a self-contained folder under `modules/`. A module has its own routes, controllers, models, migrations, and optionally a frontend bundle. Families turn modules on and off from **Settings → Modules**, and routes are gated so a module is only reachable when the family has enabled it.

Every feature is a bundled module (`tasks`, `shopping`, `spending`, `vehicles`, `recipes`, ...). `important_todos` is the smallest one and the best place to start reading: it extends tasks purely through hooks and a frontend slot. Task companions follow the same pattern — `recurring_todos`, `important_todos`, and `task_reminders` (optional due reminders via `task.serialize` / `task.saved` / MCP schema, plus a minute scheduler tick).

## Anatomy of a module

```
modules/important_todos/
├── module.json                         # manifest
├── ImportantTodosServiceProvider.php   # registers routes, hooks, dashboard items, shareables
├── ImportantFlag.php                   # a model
├── database/migrations/                # module tables (run by `php artisan modules:migrate`)
│   └── 2026_..._create_important_todos_flags_table.php
└── resources/dist/important-todos.js   # optional prebuilt frontend bundle
```

### The manifest (`module.json`)

```json
{
    "id": "important_todos",
    "name": "Important Todos",
    "version": "1.0.0",
    "provider": "Modules\\ImportantTodos\\ImportantTodosServiceProvider",
    "frontend": "resources/dist/important-todos.js",
    "requires": ["tasks"]
}
```

| Field | Meaning |
|---|---|
| `id` | Unique slug, used in routes, the `module:<id>` gate, and the enable/disable UI. |
| `name` | Human-readable name shown in Settings → Modules. |
| `version` | Module version. |
| `provider` | The service provider class that boots the module. |
| `frontend` | Path to a prebuilt frontend bundle, or `""` for a backend-only module. |
| `requires` | Other module ids this one depends on. |

### The service provider

The provider's `boot()` method is where a module wires itself into the core. Routes are grouped behind the `module:<id>` middleware so they 404 for families that haven't enabled the module:

```php
namespace Modules\Example;

use App\Support\Modules\Hooks;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ExampleServiceProvider extends ServiceProvider
{
    public function boot(Hooks $hooks): void
    {
        Route::middleware(['web', 'auth', 'module:example'])->group(function () {
            Route::get('/m/example', [ExampleController::class, 'index'])->name('example.index');
        });
    }
}
```

Inside `boot()` a module can also:

- **React to and modify core behaviour via hooks**: `$hooks->listen('event', fn)` to run on an event, `$hooks->fire('event')` to emit one, and `$hooks->filter('name', $default)` to let modules transform a value.
- **Add items to the dashboard**: `DashboardItems::register('<id>', fn)` surfaces the module's own entries (for example, the spending module lists your recent events).
- **Make an entity shareable**: `ShareableRegistry::register('<type>', Model::class)` opts a model into the core sharing system (family / invited / private visibility, per-person roles, public links). See the spending module's `SpendEvent` for a full example.
- **Broadcast realtime updates**: `Realtime::broadcast(new SomeEvent($familyId))` pushes live changes to the family's private channel.

### Tenancy

All module data is scoped to a family. Use `App\Support\Tenancy\CurrentFamily::id()` for the active family, and the provided tenant scopes / `BelongsToFamily` trait so records are automatically filtered and stamped with the current family. Never trust a family id from the request, derive it from the session.

## Migrations

Module migrations live in `modules/<id>/database/migrations/` and are applied separately from the core:

```bash
php artisan modules:migrate
```

Run it after installing or upgrading a module.

### Task reminders (`task_reminders`)

Optional companion to Tasks. Families with Tasks already on get the module enabled by a data migration; existing tasks do **not** receive reminder rows until someone sets an offset. Fire times use the family's timezone (`families.timezone` / FamilyClock). Date-only dues use `task_reminders_settings.send_hour` (default 9). Delivery is best-effort Web Push + in-app feed via the existing Notifications module (`task-reminders:tick`, send-then-stamp, ≤24h catch-up with **latest-only** per series so a downtime gap does not flood). Recurring tasks reuse `recurring_todos` (`next_occurrence` while done) — there is no second recurrence engine. DST wall times follow PHP `DateTime` rules for the family zone (spring gaps fold forward; fall-back ambiguities pick the later/standard offset).

Simple path: one offset preset (or custom minutes). Advanced options (same editor, collapsible): pre-due repeats, optional exact-due ping, optional overdue nudges. A delivery ledger tracks each fire identity so already-sent reminders are not re-sent after config edits or upgrades. Personal **snooze** (5/10/15/30/60 minutes, default 15) never changes the task due date/time; while snoozed, scheduled reminders are suppressed for that person only and coalesce into one wake when the snooze ends. Web Push notification actions (where the browser supports them) open an authenticated confirm page — the service worker does **not** mutate state by itself.

**Ledger growth / retention:** rows are created lazily per planned fire identity (and per-user snooze wakes). Indexes cover `(status, fire_at)` and `(task_id, occurrence_key)`. There is **no automated prune/retention job** in this release — completed/cancelled/sent history accumulates. Operators should monitor table growth after upgrade; automated pruning remains deferred.

## Shopping quantities

A shopping item's `quantity` is still a nullable string. Optional columns `quantity_amount`, `quantity_unit`, and `quantity_mode` describe an amount and a unit when the family used that form. Existing rows stay free text: the migration does not parse them.

`quantity_mode=structured` rewrites `quantity` from the amount and the unit symbol (or the custom unit's name). Sending `quantity` without that mode stores the text and clears the new columns, so an older client cannot leave a stale amount. A save that does not mention quantity leaves the text and the structured columns alone. Built-in keys (`pcs`, `pkg`, `multipack`, `kg`, `g`, `l`, `ml`, `bottle`, `can`, `jar`, `carton`, `bunch`, `roll`, `pair`, `bag`, `sachet`, `tray`, `tube`, `set`, `portion`) are code, not rows. A custom row that already uses one of those names is kept. A new create of that name is rejected. An item that already stores the custom slug still saves. Custom units live in `shopping_units`, one family at a time. The normalized name is unique in that family, including archived names. Normalization is NFC plus Unicode case folding, and it fails if intl is missing. The item editor reuses an active match. Settings reports a duplicate instead of creating a second row. Renaming keeps the slug, locks the unit and then the structured items, and refreshes the stored text when the new string still fits in 60 characters. A structured item write with a custom unit takes that same lock order. Archiving hides the unit from new items and leaves items that already use it. Restore brings it back under the same slug. There is no delete. Shopping settings lists these units. There is no shopping import or export. Voice, paste, quick add, recipes, and inventory still write the text only. The item editor's department control is the family catalog in the next section.

This is a fork addition. The producer tree does not have these columns. See [DECISIONS.md](DECISIONS.md).

## Shopping departments

`shopping_items.department` is still the aisle slug. `shopping_departments` is the family's name, icon, default order, and archive flag. `shopping_aisles.catalog_slug` points a shop row at that department. `shopping_shop_departments` is the shop's own order. The grocery set has nineteen departments. A family that already has the older nine keeps those rows, including a rename or an archive, and receives only the missing ones. A slug that already means something else is not overwritten; the new department gets the next free slug. A shop with no aisle rows uses the expanded grocery set and does not pick up another shop's custom departments. A shop that already saved an order keeps it.

The normalized name is unique in the family, including archived names, with the same NFC rule as a custom unit. Settings reports a duplicate. Adding the same name to a shop reuses the active department. Rename keeps the slug. A shop aisle that still shows the family name inherits the new name. A shop aisle whose name was already changed keeps that label. Archive hides it from new items, voice, paste, the shop's extra-department list, and automatic sorting. Items that already use it keep the slug, and the shop row stays in the walk order. Restore keeps the slug and offers the department again. There is no delete. The fallback `other` cannot be renamed, archived, or removed. Shopping settings lists the departments. Each shop's aisle page is still where that shop's order is changed. `shopping_shop_departments` is rebuilt from `catalog_slug` when that order changes. See [DECISIONS.md](DECISIONS.md) D14. A pharmacy aisle named Household, Baby, or Personal care keeps that shorter meaning. It is not rewritten to the grocery label.

Each person can show the list as rows or tiles, and can group items still to buy by name, shop, department, or the existing shop order. Purchased items stay below, newest first. Plus and minus on a row send a step of one, and the server applies it to the stored quantity. Confirming a purchase and confirming a restoration are separate settings and start off. The choices are stored on the user. See D15.

## Spending categories

An expense stores a category key, not a foreign key. The family can add a category, rename it, and change its icon and colour. Settings keeps one short row per category. The monthly report shows each category's count, and those amounts add up to that page's total. The month total is the sum of each converted expense, including a month with more expenses than the recent list. A missing rate still uses one-to-one, and the page does not say so. That warning is deferred. Opening a category loads the matching expenses in pages. The expenses list can group the current month by category. The mode and the sort are stored on the user. The key stays, so older expenses and the monthly total stay together. Archiving hides it from new expenses and leaves the historical ones in place, including the monthly report and the category drill-down. Restore uses the same key. Built-in categories stay. `DELETE /m/spending/categories/{id}` archives a custom category. It does not delete the row and it does not move expenses to Other. Names are unique in the family after NFC and Unicode case folding, including archived names. A custom name is shown as typed. Shopping departments are a different list. See [DECISIONS.md](DECISIONS.md) D16, D17, and D18.

## Frontend

A module may ship a prebuilt frontend bundle (referenced by `frontend` in the manifest) that the core loads when the module is enabled. Backend-only modules set `frontend` to `""`. The core frontend (shared UI, layouts, design system) lives in `resources/js`; follow its existing components and the design tokens in [docs/design/tokens.md](design/tokens.md) so new module UI stays consistent.

## Building your own

1. Copy `modules/important_todos` to `modules/<your-id>` and update `module.json`.
2. Rename the service provider and its namespace to `Modules\YourId`.
3. Add routes behind `['web', 'auth', 'module:<your-id>']`, plus any models and migrations.
4. `php artisan modules:migrate`, then enable it from **Settings → Modules**.

Read `modules/spending` for a complete, production module: controllers, models, multi-currency handling, receipts, sharing, and realtime.

## Exposing a module to AI assistants

A module can offer tools to the MCP server (Claude, ChatGPT, Cursor...) by registering them with
`McpTools::register()` from its provider. See [mcp.md](mcp.md).
