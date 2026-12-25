# MCP server (AI assistants)

Familywell exposes an [MCP](https://modelcontextprotocol.io) server so AI assistants (Claude, ChatGPT,
Cursor, VS Code and any other MCP client) can read and change a family's data on a person's behalf.

- **Address:** `https://mcp.familywell.co/mcp` (self-hosted: `https://<your host>/mcp`, or set `MCP_SERVER_URL`).
- **Auth:** OAuth 2.1 authorization code + PKCE. No API keys or personal tokens.
- **Scope of a connection:** one family, and per module _No access_, _Read_ or _Read & write_.

## Connecting an assistant

1. Add a remote MCP server in the assistant with the address above.
   Claude Code: `claude mcp add --transport http familywell https://mcp.familywell.co/mcp`.
2. The assistant opens a browser window. Sign in to Familywell if needed.
3. The consent screen asks for **one family** and what the app may do in each module. Everything starts
   at _No access_. The app always sees the family's name and members (`get_family`).
4. **Allow** sends you back to the assistant, now connected.

Every connection shows the consent screen, even for an app you connected before, so each one carries
its own family and permissions.

**Modules turned on later:** a connection's permissions are fixed when you allow it, so a module the
family enables afterwards (e.g. Calendar) stays invisible to it until you reconnect. `get_family` lists
such modules under `not_connected` with a `hint` telling the assistant to ask you to reconnect, and
Settings → Connected apps shows them as _Not included_ on each connection.

**Disconnecting:** Settings → Connected apps → _Disconnect_. Access stops immediately. Leaving a family
also cuts off every connection made for it. A connection unused for 30 days expires; reconnect it.

**Deletes:** tasks, lists, shopping items, expenses, notes and calendar events go to a 30-day trash.
Settings → Recently deleted and the `*_list_deleted` / `*_restore` tools bring it back (both read the same
per-module `TrashSource`); `trash:purge` removes it for good afterwards.

## Tools

| Module        | Read                                                                                                                                                                                                                                                                                                                                                                                | Write                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| ------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| core (always) | `get_family`, `get_today`                                                                                                                                                                                                                                                                                                                                                           | –                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Tasks         | `tasks_list_todo_lists`, `tasks_get_list`, `tasks_search`                                                                                                                                                                                                                                                                                                                           | `tasks_create_list`, `tasks_update_list`, `tasks_create_task`, `tasks_update_task`, `tasks_delete_list`, `tasks_delete_task`, `tasks_list_trash`, `tasks_restore`                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Shopping      | `shopping_list_shopping_lists`, `shopping_get_list`, `shopping_search`                                                                                                                                                                                                                                                                                                              | `shopping_create_list`, `shopping_update_list`, `shopping_add_item`, `shopping_update_item`, `shopping_delete_list`, `shopping_delete_item`, `shopping_list_trash`, `shopping_restore`                                                                                                                                                                                                                                                                                                                                                                                                                       |
| Spending      | `spending_list_expenses`, `spending_get_expense`, `spending_get_summary`, `spending_list_categories`                                                                                                                                                                                                                                                                                | `spending_add_expense`, `spending_update_expense`, `spending_delete_expense`, `spending_list_trash`, `spending_restore`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Notes         | `notes_list`, `notes_get`, `notes_search`                                                                                                                                                                                                                                                                                                                                           | `notes_create`, `notes_update`, `notes_delete`, `notes_list_trash`, `notes_restore`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| Vehicles      | `vehicles_list`, `vehicles_get`, `vehicles_get_history`, `vehicles_export_history` (signed PDF link, 24 h), `vehicles_list_fuel_cards`, `vehicles_get_fuel_card`                                                                                                                                                                                                                    | `vehicles_log_mileage`, `vehicles_log_fuel`, `vehicles_add_maintenance`, `vehicles_update_maintenance`, `vehicles_complete_maintenance`, `vehicles_add_repair`, `vehicles_add_expense`, `vehicles_add_document`, `vehicles_attach_file`, `vehicles_delete_record`, `vehicles_delete_vehicle`                                                                                                                                                                                                                                                                                                                 |
| Contacts      | `contacts_list` (with search), `contacts_get`                                                                                                                                                                                                                                                                                                                                       | `contacts_create`, `contacts_update`, `contacts_delete`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Birthdays     | `birthdays_list` (soonest first, `within_days`)                                                                                                                                                                                                                                                                                                                                     | `birthdays_add`, `birthdays_update`, `birthdays_delete`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Recipes       | `recipes_list` (search title / tag / ingredient), `recipes_get`, `recipes_scale`                                                                                                                                                                                                                                                                                                    | `recipes_create`, `recipes_update`, `recipes_set_photo`, `recipes_add_to_shopping`, `recipes_delete`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| Inventory     | `inventory_list`, `inventory_get`, `inventory_list_needs_attention`, `inventory_lookup_barcode`, `inventory_list_warehouses`, `inventory_get_warehouse`, `inventory_list_locations`, `inventory_list_assets`, `inventory_get_asset`, `inventory_list_asset_maintenance`, `inventory_list_upcoming_maintenance`, `inventory_list_asset_warranties`, `inventory_list_asset_documents` | `inventory_add_item`, `inventory_update_item`, `inventory_adjust_quantity`, `inventory_add_to_shopping`, `inventory_receive`, `inventory_consume`, `inventory_transfer`, `inventory_waste`, `inventory_reverse_movement`, `inventory_delete_item`, `inventory_list_trash`, `inventory_restore`, `inventory_create_warehouse`, `inventory_create_location`, `inventory_register_asset`, `inventory_transfer_assets`, `inventory_update_asset`, `inventory_update_asset_purchase`, `inventory_update_asset_warranty`, `inventory_record_asset_maintenance`, `inventory_close_asset`, `inventory_restore_asset` |
| Projects      | `projects_list`, `projects_get`                                                                                                                                                                                                                                                                                                                                                     | `projects_create`, `projects_update`, `projects_add_task`, `projects_update_task`, `projects_delete_task`, `projects_delete`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| Calendar      | `calendar_list_entries`, `calendar_get_event`, `calendar_list_categories`                                                                                                                                                                                                                                                                                                           | `calendar_create_event`, `calendar_update_event`, `calendar_delete_event`, `calendar_add_todo`, `calendar_update_todo`, `calendar_delete_todo`, `calendar_add_mark`, `calendar_update_mark`, `calendar_delete_mark`, `calendar_set_day_note`, `calendar_delete_day_note`, `calendar_create_category`, `calendar_update_category`, `calendar_list_trash`, `calendar_restore`                                                                                                                                                                                                                                  |

**Shopping quantity.** Every item payload still has `quantity` (the text). It also has `quantity_mode`, `quantity_amount`, and `quantity_unit`, which are null when the item is free text. `shopping_add_item` and `shopping_update_item` accept those three as optional fields. Omit them and send `quantity`, and the item stays free text; on update that also clears a structured amount. An update that does not mention quantity, such as a note, leaves the amount and unit in place. `quantity_mode` `structured` stores the amount and unit and rewrites `quantity`. The unit is a built-in key (`pcs`, `pkg`, `multipack`, `kg`, `g`, `l`, `ml`, `bottle`, `can`, `jar`, `carton`, `bunch`, `roll`, `pair`, `bag`, `sachet`, `tray`, `tube`, `set`, `portion`) or a custom unit slug from that family. Custom names are unique per family. Clients that only read `quantity` keep working. The shopping widget still adds items as text. The widget display uses the host locale and the structured amount/unit to show compact unit labels (`2 szt.` in Polish) when that locale is one of the ten supported languages. The structured MCP payload stays canonical (`2 pcs`). If the host omits the locale, sends an unsupported locale, or the item uses a custom unit, the widget falls back to the stored `quantity` text. The plus and minus buttons on the web list send `quantity_step` of 1 or -1. MCP does not use that field. An empty update body still toggles `bought`. A web confirmation sends `bought` true or false and does not toggle.

**Shopping aisle.** The item payload field is still `aisle`, the string stored in `shopping_items.department`. `shopping_update_item` does not take a department. A note or quantity change leaves that string as it was. An unknown slug is still a valid stored value. Family department names are not a second field. A structured quantity still returns `quantity` together with the amount, unit, and mode. A custom unit used in that write is locked the same way as a rename, so the text matches the unit name.

**Spending categories.** `spending_list_categories` still returns `key` and `name`, and now also `archived`. An archived category remains so a historical expense can be named. `spending_add_expense` accepts only an active key. `spending_update_expense` may keep the key the expense already has when that category is archived. It cannot switch the expense onto a different archived key. The web delete route archives a custom category and does not remove it. There is no MCP tool that deletes a category.

**Files:** MCP has no upload primitive, so tools that take a file (`vehicles_add_document`,
`vehicles_attach_file`, and the optional file on `vehicles_add_repair` / `vehicles_complete_maintenance`) accept it
three ways through `App\Support\Mcp\IncomingFile`: `file` = `{download_url}` (what ChatGPT passes for a file
attached in the chat, enabled by the tool's `_meta['openai/fileParams']`), `file_url` (public https), or
`file_base64` + `file_name` (clients that can read local files). PDF/JPEG/PNG/WebP/HEIC up to 12 MB, sniffed from
the bytes. URL downloads are https-only, refuse private/reserved addresses on every hop, pin the vetted address,
and stop reading past the size cap. A service invoice/deviz is filed as a `service_invoice` document (service
records have no attachments of their own). Claude.ai cannot pass the bytes of a chat attachment; there the
assistant creates the record and links the person to the app page to upload the file.

**Fuel cards:** `vehicles_list_fuel_cards` and `vehicles_get_fuel_card` return cards the current adult member may view: shared family cards, plus that member's own private cards. Another member's private card is not listed and a direct id is treated as missing. Family administrator status does not bypass a private card. `vehicles_log_fuel` still accepts the original litres/cost fields. Optional `fuel_card_id`, original quantity/unit, currency and `settled_amount` follow the same authorization, FX and accounting rules as the web form. Employer-funded fills do not create a household expense. Ordinary Spending MCP summaries omit household-excluded expenses.

**Mileage dates:** `vehicles_log_mileage` takes an optional past `date`. A reading dated before today goes into the
history at that date, must fit between the readings around it (and not exceed today's odometer), and leaves the
current odometer alone.

**Planned maintenance:** `vehicles_add_maintenance` takes intervals (`every_km` / `every_months`, recurring) and/or
a due point (`due_km` / `due_on`). With only a due point it is a one-off job, e.g. a quoted brake job "in about
2,000 km": it shows as due like any service, and completing it records it in the history and removes the schedule.
On a recurring service a due point brings this occurrence forward and is cleared on completion. Same rules as the
app's maintenance form (`VehicleMaintenanceSchedule::rules`).

**Recipe calculator:** `recipes_scale` takes one target: `servings`, a total (`yield_amount` + `yield_unit`, e.g.
800 g), or what you have of one ingredient (`have_ingredient` + `have_amount` + `have_unit`, e.g. 400 g of flour).
g/kg, ml/l and spoons convert; "to taste" (no qty) and `scalable: false` items never change. The maths is
`Modules\Recipes\RecipeScale`, the PHP twin of `resources/js/lib/recipe-scale.js` (web page + widget); both run
`tests/fixtures/recipe-scale.json`, so change them together. `recipes_add_to_shopping` also needs Shopping on and
_Read & write_ for Shopping on the connection. Photos go out as signed URLs (valid ~2 days) because the widget and
the public guest page have no session.

**Task extensions:** when a family has Important to-dos or Recurring to-dos on, `tasks_create_task` and
`tasks_update_task` gain `important` / `recurrence` parameters and task payloads carry those fields. The Tasks
tools run the same `task.serialize` and `task.saved` hooks as the web editor, and extensions add their tool
parameters through the `task.mcp.schema` filter, so Tasks itself knows nothing about them.

Contacts, birthdays, projects and car records have no trash: their delete tools are permanent,
marked destructive (clients ask before running them) and tell the assistant to confirm with the person first.
Inventory items go to a 30-day trash (`inventory_list_trash` / `inventory_restore`). Archive hides a catalog
product without deleting its ledger. Stock changes go through receive, consume, transfer and waste; posted
movements can be reversed when the inverse is still possible. `inventory_lookup_barcode` is read-only and
never changes stock. Open Food Facts is contacted only when `look_up_off` is true and the family enabled it.
Inventory quantities are exact decimal strings. Read `quantity_exact` (also mirrored in `quantity`) and send
receive, consume, transfer, waste, add, update and adjust amounts as strings such as `"1.001"`. A JSON number
is formatted at six decimal places after PHP has already decoded it, so it is not the authoritative path.

Inventory and Shopping now share one family category catalog. After the shared-taxonomy upgrade,
`household` means Household Cleaning and `supplies` means Household Supplies. Invite.11 Inventory used
`household` for general household supplies, so that stored key is rewritten to `supplies`. `drinks` and
`cleaning` remain accepted aliases for `beverages` and `household`. Shopping `household` stays Household
Cleaning. New MCP clients should send canonical keys and `category_contract=canonical`. A migrated family
rejects a bare `household` write or list filter, because that key is ambiguous. Send `supplies`, or send
`household` with `category_contract=legacy` to keep the invite.11 Inventory meaning, or
`category_contract=canonical` to select Household Cleaning. Updates that omit `category` keep the stored
canonical key.

Inventory warehouses are family-scoped. `inventory_list_warehouses` and `inventory_get_warehouse` list them.
`inventory_list_locations` accepts an optional `warehouse_id`. `inventory_create_warehouse` and
`inventory_create_location` are administrator writes. A location create may omit `warehouse_id` when
`parent_id` already determines the warehouse. Existing location-based receive, consume, transfer and waste
tools stay compatible: a valid location id determines the warehouse, so clients do not need to send
`warehouse_id`. Cross-warehouse stock moves still go through `inventory_transfer`. Quantities remain exact
decimal strings.

Products expose `tracking_mode` (`consumable`, `durable`, `asset`). Generic receive, consume, transfer, waste and
adjust tools refuse individually tracked products. Those products change stock only through
`inventory_register_asset` and `inventory_transfer_assets`, or by reversing an asset movement. Shopping
put-away for an asset product stays pending until each received piece is registered as an identified
asset. `inventory_receive` on an asset product requires `assets` or `count`, and `occurrence_id` when
the receipt belongs to a Shopping purchase. Quantity-only receive is refused. Lists accept `limit` and
`cursor` and return `next_cursor` when more records exist. `inventory_get_asset` also returns
optional purchase and warranty fields, maintenance, and document metadata. History uses `cursor`
or `history_cursor`. Maintenance, documents, photos and the combined timeline use
`maintenance_cursor`, `documents_cursor`, `photos_cursor` and `timeline_cursor`, and return the
matching `*_next_cursor` when more records exist. `inventory_list_upcoming_maintenance` pages
plans with `cursor`, recently completed rows with `recent_cursor`, and assets under repair with
`repair_cursor`. `inventory_update_asset_purchase`
and `inventory_update_asset_warranty` change those metadata fields and never create a Spending record.
`inventory_record_asset_maintenance`, `inventory_list_asset_maintenance`, `inventory_list_upcoming_maintenance`
and `inventory_list_asset_warranties` cover service history and upcoming dates. `inventory_list_asset_documents`
returns document metadata only: no file contents and no storage paths. `inventory_close_asset` and
`inventory_restore_asset` end or restore ownership through the authoritative asset service. Category
filters keep the existing `category_contract` rules: after the shared-taxonomy upgrade a bare
`household` filter is rejected.

Vehicle deletes run the same path as the app's delete button and free stored files. `vehicles_delete_record` also removes a
single mileage reading (the app has no button for that): deleting the newest reading, when the odometer still shows
it, sets the odometer back to the previous reading.

Vehicle distances are kilometres in and out (miles are only a display setting).

Tools act **as the person who connected**: the same sharing rules as the web app apply (a private list
of another member is invisible), the same validation, and the same notifications to the family.
`spending_get_summary` converts each stored base amount once and adds those integers, the same way as the
monthly page for that scope. `shopping_update_item` still sets a quantity when one is sent. The web editor
can also say the quantity was not touched, and that save leaves a newer quantity in place.

**Calendar:** `calendar_list_entries` returns every event in a date range (repeats expanded) plus, from modules
this connection may read, task due dates, birthdays, car maintenance due dates and project starts — all
as one unified `items` list. A module's items appear only when the token can also read that module
(e.g. without Tasks access, `calendar_list_entries` carries calendar events and birthdays but not task due
dates). An optional `sources` (e.g. `["calendar","birthdays"]`) narrows the list further; it can never add
a module the token cannot read, and unknown ids are ignored. Birthday titles and "day N of M" come out in
the person's Familywell language. Dated event to-dos are calendar items too (kind `task`, source `calendar`). `calendar_get_event`
returns one event with its people and to-dos (sub-tasks included). `calendar_create_event`,
`calendar_update_event` and `calendar_delete_event` take a `repeat`; editing or deleting a repeating
event applies to the whole series, not a single occurrence. `calendar_add_todo` adds a to-do linked to
an event (shown on the event's page, with no page of its own); `calendar_update_todo` edits or ticks it
and `calendar_delete_todo` deletes it (with its sub-tasks). Event to-dos are not reachable through
`tasks_update_task`, which only covers tasks in a to-do list. A linked project only appears for people
who can see it. Range requests are capped at 400 days. `calendar_list_trash` / `calendar_restore`
work like the other modules' trash tools; restoring an event brings back its to-dos.

**Days inside an event:** an event longer than one day has days. `calendar_get_event` returns them as `days`
(`start`, `end`, `marks`, `notes`) for one occurrence; pass `day` (a date inside it) to pick a later occurrence of a
repeating event. A mark is a short label on some of those days ("Fish allowed" on Lent's weekends):
`calendar_add_mark` / `calendar_update_mark` take `dates`, stored as day indexes from the occurrence's start, so a
yearly event's marks come back on the same days next year; the payload has both `days` (indexes) and `dates`. A day
note is one note per date (`calendar_set_day_note` replaces it, `calendar_delete_day_note` removes it); notes belong
to real dates, so they do not carry over. A day's to-dos are the event to-dos due on it (`calendar_add_todo` with
that `due_date`). Deleted marks and notes go to the trash (`mark`, `day_note` in `calendar_list_trash`).

**Categories:** `calendar_list_categories` returns the five built-ins (`id` null, can't change) and the family's own.
Any member can `calendar_create_category`; renaming (`calendar_update_category`) is admin-only, as in the app. There is
no delete tool: deleting a category takes it off its events, which the trash can't undo, so that stays in the app.
An event given a `category` without a `color` takes the category's colour, like the event sheet.

## Widgets (MCP Apps)

Hosts that support [MCP Apps](https://modelcontextprotocol.io/extensions/apps/overview) (Claude, Claude
Desktop, ChatGPT, VS Code Copilot, ...) show an interactive widget next to a read tool's result instead
of only the JSON. Other clients see the same JSON as before.

| Widget      | Tools                                                                              | What you can do in it                                                                                            |
| ----------- | ---------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| `tasks`     | `tasks_get_list`, `tasks_search`                                                   | tick tasks and sub-tasks, add a task                                                                             |
| `shopping`  | `shopping_get_list`, `shopping_search`                                             | items by aisle, tick as bought, add an item, full screen                                                         |
| `project`   | `projects_get`                                                                     | progress, tick tasks, add a task, dependencies, linked lists                                                     |
| `today`     | `get_today`                                                                        | tick off due tasks, shopping items, project tasks and event to-dos                                               |
| `spending`  | `spending_get_summary`, `spending_list_expenses`                                   | totals by category/shop, switch period                                                                           |
| `inventory` | `inventory_list_needs_attention`, `inventory_list`                                 | -/+ stock, add to shopping                                                                                       |
| `vehicle`   | `vehicles_get`, `vehicles_list`, `vehicles_get_history`                            | odometer, mark maintenance done, documents, history                                                              |
| `birthdays` | `birthdays_list`                                                                   | countdowns (read only)                                                                                           |
| `note`      | `notes_get`                                                                        | tick the note's `- [ ]` checklists                                                                               |
| `contact`   | `contacts_get`                                                                     | call / email / map links                                                                                         |
| `recipe`    | `recipes_list`, `recipes_get`, `recipes_scale`, `recipes_create`, `recipes_update` | photo, calculator (servings / total / I have…), scaled ingredients, tickable steps, add to shopping, full screen |
| `calendar`  | `calendar_list_entries`, `calendar_get_event`                                      | agenda by day (a multi-day item shows as day N of M), or one event with its people and to-dos (read only)        |

Only image widgets (`Widget::IMAGES`, the recipe widget) get a CSP `resourceDomains` entry, for this app's own
origin (signed photo URLs). Widgets change data only by calling the normal write tools through the host, so a _Read_ connection gets
a view-only widget (a change says it needs _Read & write_). After a change the widget tells the model
what the person did (`ui/update-model-context`), so the next turn knows.

**How:** `App\Mcp\Apps\Widget` is one `AppResource` per widget (`ui://familywell/<widget>`, permanent: hosts cache the tool list from connect time, so never rename one, registered in
`FamilywellServer::boot`). Its page is `resources/views/mcp-app.blade.php`: laravel/mcp's SDK shell plus
`resources/mcp-apps/core.{css,js}` (shared runtime: `FW.start`, `FW.act`, `FW.h`, ...) and
`resources/mcp-apps/<widget>.js`, all inlined, so the CSP needs no external domains. A tool opts in with
`protected ?string $app = '<widget>';`. New widget: a line in `Widget::WIDGETS` plus its JS file.

**Full screen:** a widget listed in `Widget::FULLSCREEN` and started with `FW.start(render, { fullscreen: true })`
declares `availableDisplayModes: ["inline", "fullscreen"]` and shows a _Full screen_ button when the host
offers that mode (`ui/request-display-mode`). laravel/mcp's SDK hardcodes `appCapabilities: {}`, so
`Widget::sdk()` patches that literal; `AppsTest` fails if a package update changes it.

## How it works

```
assistant ──POST /mcp (Bearer)──▶ auth:api (Passport) ▶ McpFamilyContext ▶ FamilywellServer ▶ tools
discovery   /.well-known/oauth-protected-resource[/mcp]   /.well-known/oauth-authorization-server
OAuth       POST /oauth/register (RFC 7591)   GET|POST|DELETE /oauth/authorize (consent)   POST /oauth/token
```

- `routes/mcp.php` registers everything above, outside the `web` group. Passport's own routes are off
  (`Passport::ignoreRoutes()`); only what this flow needs is registered.
- **Scopes:** `mcp:use`, `family:<id>` (exactly one), `<module>:read`, `<module>:write`. The consent
  form (`App\Http\Controllers\OAuth\ApproveController`) decides them; `App\Support\Mcp\ScopeRepository`
  accepts the dynamic family scope and ignores what the client asked for. Passport copies scopes onto
  refreshed tokens, so the family binding survives refresh.
- **`McpFamilyContext`** reads `family:<id>` from the token, re-checks membership on every request, and
  sets `CurrentFamily`, so module queries are scoped exactly as in the web app.
- **One permission gate:** `App\Mcp\Tool::shouldRegister()` lists a tool only if the module is enabled
  for the family and the token has `<module>:<access>`. An unlisted tool cannot be called.
- Access tokens last 1 hour, refresh tokens 30 days. Rate limit: 120 calls per minute per token.

## Adding tools to a module

1. Create tool classes in `modules/<id>/Mcp/`, extending `App\Mcp\Tool`:

    ```php
    #[IsReadOnly]
    class ListThings extends Tool
    {
        protected string $module = 'things';   // your module id
        protected string $access = 'read';     // or 'write'
        protected string $name = 'things_list';
        protected string $description = 'What the assistant should know to pick this tool.';

        public function schema(JsonSchema $schema): array { return $this->pageSchema($schema); }

        public function handle(Request $request): Response
        {
            $page = $this->page(Thing::query()->visibleTo($this->user()->id), $request);

            return Response::json(['things' => $page['items'], 'next_cursor' => $page['next_cursor']]);
        }
    }
    ```

    Re-check per-row access (`ShareAccess`) in `handle()`; scopes are already enforced. Return
    `Response::error()` for not-found or rule violations. Annotate writes with `#[IsIdempotent]` or
    `#[IsDestructive]` where they apply. Put a rule that lives in a controller on the model instead and
    call it from both (see `TaskList::addTask`), rather than duplicating it.

2. Register them in your service provider's `boot()`:

    ```php
    McpTools::register('things', 'Things', [Mcp\ListThings::class, /* ... */]);
    ```

    That also creates the `things:read` / `things:write` scopes and the module's row on the consent screen
    (shown only in families that have the module enabled).

3. **Trash:** give deletable models `SoftDeletes` (plus `CascadesTrash` with `$trashChildren` /
   `$trashParents` for parent/child rows) and register them with `Trash::register(Model::class)` so
   `trash:purge` cleans them up after `config('familywell.trash_days')`. Implement `App\Support\Trash\TrashSource`
   (list + restore, applying your sharing rules) and register it with `Trash::source('things', ThingsTrash::class)`:
   it feeds Settings → Recently deleted, and your MCP trash tools should call it too.

## Operations

- **Keys:** Passport signs tokens with an RSA pair from `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`
  (newlines as literal `\n`). `.do/apply.sh` generates them into `.env.do` and injects them as secrets.
  Rotating them disconnects every app. Locally, `php artisan passport:keys` writes `storage/oauth-*.key`.
- **Env:** `MCP_AUTHORIZATION_SERVER` (the host that runs OAuth, `https://familywell.co` in production)
  and `MCP_SERVER_URL` (the address shown in Settings).
- **DNS:** `mcp.familywell.co` is an ALIAS domain on the app (`.do/app.yaml`) with a Cloudflare CNAME
  to the app ingress. No host-based routing: every route answers on both hosts.
- **Tests:** `tests/Feature/Mcp/` drives the real OAuth flow (`mcpConnect()` in `tests/Pest.php`) with
  keys generated at runtime.

Not in v1: personal access tokens, MCP resources/prompts, split/balance editing and receipts over MCP, a "last used" date.
