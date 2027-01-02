<?php

namespace Modules\Shopping;

use App\Models\EntityVisit;
use App\Models\User;
use App\Support\Add\AddContext;
use App\Support\Add\AddKinds;
use App\Support\Dashboard\DashboardAgenda;
use App\Support\Dashboard\DashboardItems;
use App\Support\Dashboard\DashboardSummaries;
use App\Support\Engagement;
use App\Support\Mcp\McpTools;
use App\Support\Media\StoredImage;
use App\Support\Modules\ModuleRegistry;
use App\Support\Search\SearchSources;
use App\Support\Sharing\ShareableRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use App\Support\Trash\Trash;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\NotificationCategories;
use Modules\Shopping\Mcp\ShoppingData;

class ShoppingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // "Just say it" in the Add sheet (AddKinds): things to buy, or a whole new shopping list. Items go to the list
        // on screen, else the list this person added to last, else their first list (else a new one); the card names
        // that list up front (target). Already on the list (not bought) = merged, not added twice (design H2c).
        // The lists this person can add to, in their order: what the reader may pick for `list`.
        $lists = fn (User $user) => ShoppingList::visibleTo($user->id)->whereNull('archived_at')->orderBy('position');
        $pickList = function (User $user, AddContext $ctx, array $v = []) use ($lists): ?ShoppingList {
            // Picked by hand in Add details: that list; one this person can't add to is an error, never a silent fallback.
            if (filled($v['list_id'] ?? null)) {
                $list = ShoppingData::list($user, $v['list_id']);

                return $list && ! $list->archived_at ? $list : throw ValidationException::withMessages(['list_id' => Translations::get('add_details.list_gone')]);
            }
            // A list the person named, or the heading of a photographed list ("Oana"): that existing list first.
            $named = filled($v['list'] ?? null) ? $lists($user)->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $v['list']))])->first() : null;
            $lastList = ShoppingItem::where('created_by', $user->id)->latest('id')->value('shopping_list_id');

            return $named
                ?? ($ctx->module === 'shopping' && $ctx->entityId ? ShoppingData::list($user, $ctx->entityId) : null)
                ?? ($lastList ? ShoppingData::list($user, $lastList) : null)
                ?? $lists($user)->first();
        };
        AddKinds::register('shopping_item', 'shopping', [
            'fields' => [
                // Each thing with its amount ("six pack" of "Schweppes Lămâie și Zmeură"): the reader splits them.
                // 'split': each thing becomes its own card in the Add sheet (its own shop / details, design H2e).
                'items' => ['type' => 'list', 'required' => true, 'of' => ['name' => 'text', 'quantity' => 'text'], 'split' => true],
                // Which existing list, when the input names one. Shown as the card's destination, not as a field.
                'list' => ['type' => 'text', 'options' => fn (User $user) => $lists($user)->pluck('name')->all(), 'hidden' => true],
                // Where to buy them ("milk from Lidl"). Free text: a new shop is fine (addItem adds it to Shops).
                'shop' => ['type' => 'text'],
                // Add details: the Classic item editor's For / Note / Due date, for every thing on the card, and the
                // list by hand. (Its department isn't offered: the aisle guesser files each thing, as on a quick add.)
                'who' => ['type' => 'text', 'ask' => 'member', 'details' => true],
                'note' => ['type' => 'note', 'details' => true],
                'due' => ['type' => 'date', 'details' => true],
                'list_id' => ['type' => 'choice', 'details' => true, 'choices' => fn (User $user) => $lists($user)->get(['id', 'name'])
                    ->map(fn ($l) => ['value' => (string) $l->id, 'label' => $l->name])->all()],
            ],
            'target' => fn (User $user, AddContext $ctx, array $v) => $pickList($user, $ctx, $v)?->name ?? Translations::get('nav.shopping'),
            'save' => function (User $user, array $v, AddContext $ctx) use ($pickList) {
                // Same rules as the Classic store (ShoppingController::storeItem).
                $extra = Validator::validate(['note' => $v['note'] ?? null, 'due_date' => $v['due'] ?? null], [
                    'note' => ['nullable', 'string', 'max:255'], 'due_date' => ['nullable', 'date'],
                ]) + ['assigned_to' => $ctx->memberId($v['who'] ?? null)];
                // {name, quantity} per thing (a bare string still works: just the name).
                $items = array_values(array_filter(array_map(function ($i) {
                    $row = ['name' => mb_substr(trim((string) (is_array($i) ? ($i['name'] ?? '') : $i)), 0, 255)];
                    if (is_array($i) && filled($i['quantity'] ?? null)) {
                        $row['quantity'] = mb_substr(trim((string) $i['quantity']), 0, 60);
                    }

                    return $row;
                }, (array) ($v['items'] ?? [])), fn ($i) => $i['name'] !== ''));
                throw_if($items === [], ValidationException::withMessages(['items' => 'Nothing to buy was read.']));
                $list = $pickList($user, $ctx, $v) ?? ShoppingList::createFor($user, ['name' => Translations::get('nav.shopping')]);
                // An existing shop keeps its spelling ("lidl" -> "Lidl"), so it doesn't split into two shops.
                $shop = mb_substr(trim((string) ($v['shop'] ?? '')), 0, 120);
                $store = $shop === '' ? null : (ShoppingShop::whereRaw('lower(name) = ?', [mb_strtolower($shop)])->value('name') ?? $shop);
                foreach ($items as $item) {
                    if (! ShoppingItem::activeDuplicate($list, $item['name'])) {
                        ShoppingData::addItem($user, $list, $item + $extra + ['store' => $store]);
                    }
                }

                return ['title' => implode(', ', array_column($items, 'name')), 'url' => "/m/shopping/lists/{$list->id}"];
            },
        ]);
        AddKinds::register('shopping_list', 'shopping', [
            'fields' => [
                'name' => ['type' => 'text', 'required' => true],
            ],
            'save' => function (User $user, array $v) {
                $data = Validator::validate(['name' => $v['name'] ?? null], ['name' => ['required', 'string', 'max:255']]);
                $list = ShoppingList::createFor($user, $data);
                ShoppingData::changed();

                return ['title' => $list->name, 'url' => "/m/shopping/lists/{$list->id}"];
            },
        ]);
        // A shop the family buys from (the Shops tab), on its own: "add Kaufland to my shops".
        AddKinds::register('shopping_shop', 'shopping', [
            'fields' => [
                'name' => ['type' => 'text', 'required' => true],
            ],
            'save' => function (User $user, array $v) {
                $data = Validator::validate(['name' => trim((string) ($v['name'] ?? ''))], ['name' => ['required', 'string', 'max:120']]);
                $shop = ShoppingShop::whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->first() ?? ShoppingShop::create($data);
                ShoppingData::changed();

                return ['title' => $shop->name, 'url' => "/m/shopping/shops/{$shop->id}"];
            },
        ]);
        AddKinds::screen('shopping', fn (?int $id, User $user) => $id && ($l = ShoppingData::list($user, $id)) ? "the shopping list {$l->name}" : null);

        // "Your modules" tile: what's still to buy on the lists this person can see.
        DashboardSummaries::register('shopping', fn (int $userId) => ['key' => 'dashboard.sum_shopping', 'params' => [
            'count' => ShoppingItem::where('bought', false)->whereHas('list', fn ($q) => $q->visibleTo($userId))->count(),
        ]]);
        // Adding a ShoppingItem counts as using this module (paywall timing + the admin's progress bar).
        Engagement::track('shopping', ShoppingItem::class);
        // Classic add's sub line ("last: bananas"): this person's newest item they can still see, through its list's sharing.
        AddKinds::last('shopping', fn (User $u) => ShoppingItem::where('created_by', $u->id)->whereHas('list', fn ($q) => $q->visibleTo($u->id))->latest('id')->value('name'));

        // MCP: tools an AI assistant can use on this module, gated by the `shopping:read` / `shopping:write`
        // scopes the person grants on the consent screen (see docs/mcp.md).
        McpTools::register('shopping', 'Shopping', [
            Mcp\ListLists::class, Mcp\GetList::class, Mcp\Search::class,
            Mcp\CreateList::class, Mcp\UpdateList::class, Mcp\AddItem::class, Mcp\UpdateItem::class,
            Mcp\DeleteList::class, Mcp\DeleteItem::class, Mcp\ListDeleted::class, Mcp\Restore::class,
        ]);

        // Reversible delete: trashed rows are purged after the retention window (trash:purge).
        // What this module shows in Settings > Recently deleted and its MCP trash tools.
        Trash::source('shopping', ShoppingTrash::class);
        Trash::register(ShoppingList::class);
        Trash::register(ShoppingItem::class);
        // Opt shopping lists into the core sharing system (addressable as `shopping_list` in share URLs).
        ShareableRegistry::register('shopping_list', ShoppingList::class);

        NotificationCategories::register('shopping', 'Shopping', 'shopping-cart');

        // "Pick up where you left off": grocery lists this user opened in the last few days, tagged
        // with when so the dashboard can order them across modules. Respects visibility.
        DashboardItems::register('shopping', function () {
            $userId = auth()->id();
            $familyId = CurrentFamily::id();
            if (! $userId || ! $familyId || ! app(ModuleRegistry::class)->isEnabled('shopping', $familyId)) {
                return [];
            }

            $visits = EntityVisit::recentMap('shopping_list');
            if ($visits->isEmpty()) {
                return [];
            }

            return ShoppingList::query()
                ->withCount(['items', 'items as bought_count' => fn ($q) => $q->where('bought', true)])
                ->with(['shareSetting', 'shares'])
                ->whereIn('id', $visits->keys())
                ->whereNull('archived_at')
                ->get()
                ->filter(fn (ShoppingList $l) => $l->visibility() === 'family' || $l->shares->contains('user_id', $userId))
                ->map(fn (ShoppingList $l) => [
                    'title' => $l->name,
                    'subtitle' => "{$l->bought_count} of {$l->items_count} items",
                    'href' => "/m/shopping/lists/{$l->id}",
                    'category' => 'shopping',
                    // The list's own icon slug + colour swatch (lib/shopping.ts resolves them, like the lists page).
                    'icon' => $l->icon ?: 'cart',
                    'color' => $l->color,
                    'visitedAt' => $visits[$l->id]->toIso8601String(),
                ])->values()->all();
        });

        // Today / This Week: open grocery items given a due date, due through the end of this week,
        // in a non-archived list the user can see.
        DashboardAgenda::register('shopping', function () {
            $userId = auth()->id();
            $familyId = CurrentFamily::id();
            if (! $userId || ! $familyId || ! app(ModuleRegistry::class)->isEnabled('shopping', $familyId)) {
                return [];
            }

            $weekEnd = DashboardAgenda::until();

            return ShoppingItem::query()
                ->whereNotNull('due_date')
                ->where('bought', false)
                ->whereDate('due_date', '<=', $weekEnd)
                ->with(['list.shareSetting', 'list.shares'])
                ->get()
                ->filter(fn (ShoppingItem $i) => $i->list && ! $i->list->archived_at
                    && ($i->list->visibility() === 'family' || $i->list->shares->contains('user_id', $userId)))
                ->map(fn (ShoppingItem $i) => [
                    'title' => $i->name,
                    'subtitle' => $i->list->name,
                    'href' => "/m/shopping/lists/{$i->shopping_list_id}",
                    'icon' => 'shopping-cart',
                    'dueDate' => $i->due_date->toDateString(),
                    'toggleUrl' => "/m/shopping/items/{$i->id}", 'toggleBody' => ['bought' => true], // the dashboard tick sends this: set bought, never flip
                    'kind' => 'shopping_item', // kind + id: get_today's widget ticks it off via the MCP tool
                    'id' => $i->id,
                ])->values()->all();
        });

        // H5 search: grocery items (name/note) AND the lists themselves (name/store), each a hit of its
        // own, capped at 20 total so one module can't crowd out the others. Only lists/items this user
        // can see (visibleTo), same rule as shopping_search above.
        SearchSources::register('shopping', function (string $q, int $userId) {
            $rows = [];
            $items = SearchSources::ilike(
                ShoppingItem::query()->with('list')->whereHas('list', fn ($l) => $l->visibleTo($userId)),
                ['name', 'note'], $q
            )->orderByDesc('id')->limit(20)->get();
            foreach ($items as $item) {
                $rows[] = [
                    'module' => 'shopping', 'title' => $item->name,
                    'meta' => trim(implode(' · ', array_filter([
                        $item->list?->name, $item->quantity,
                        Translations::get($item->bought ? 'search.bought' : 'search.to_buy'),
                    ]))),
                    'href' => "/m/shopping/lists/{$item->shopping_list_id}", 'icon' => 'shopping-cart',
                ];
            }
            $lists = SearchSources::ilike(
                ShoppingList::query()->visibleTo($userId)->whereNull('archived_at'),
                ['name', 'store'], $q
            )->orderByDesc('id')->limit(20)->get();
            foreach ($lists as $list) {
                $rows[] = [
                    'module' => 'shopping', 'title' => $list->name,
                    'meta' => $list->store ?: Translations::get('nav.shopping'),
                    'href' => "/m/shopping/lists/{$list->id}", 'icon' => 'shopping-cart',
                ];
            }

            return array_slice($rows, 0, 20);
        });

        // Shop logos the weekly sweep found (ShopBrands, FindShopLogos): stored on the media disk, served with a year's cache so
        // a browser asks once. Not behind auth: a brand's public logo, nothing about a family. Missing logos 404 without touching R2 when it is unconfigured.
        Route::get('brands/x/{slug}.png', function (string $slug) {
            abort_unless(preg_match('/^x-[a-z0-9-]+$/', $slug), 404);
            $disk = Storage::disk(StoredImage::disk());
            abort_unless($disk->exists("brands/{$slug}.png"), 404);

            return response($disk->get("brands/{$slug}.png"), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=31536000, immutable']);
        })->name('shopping.brand-logo');

        $this->commands([FindShopLogos::class, CleanBoughtItems::class]);
        // Weekly sweep for logos of shop names no known brand matched (Monday night, quiet hours).
        $this->callAfterResolving(Schedule::class, function ($schedule) {
            $schedule->command('shops:find-logos')->weeklyOn(1, '03:00')->withoutOverlapping();
            $schedule->command('shopping:clean-bought')->dailyAt('04:00')->withoutOverlapping();
        });

        // Full Inertia pages (a whole app section, not a dashboard widget). Gated by `module:shopping`
        // so it is only reachable when the family has enabled it.
        Route::middleware(['web', 'auth', 'family', 'module:shopping'])
            ->prefix('m/shopping')
            ->name('shopping.')
            ->group(function () {
                Route::get('/', [ShoppingController::class, 'index'])->name('index');
                Route::post('/scan/resolve', [ShoppingScanController::class, 'resolve'])->name('scan.resolve');
                Route::get('/settings', [ShoppingController::class, 'settings'])->name('settings');
                Route::patch('/settings', [ShoppingController::class, 'updateSettings'])->name('settings.update');
                Route::patch('/appearance', [ShoppingController::class, 'updateAppearance'])->name('appearance.update');
                Route::get('/settings/shops', [ShoppingController::class, 'yourShops'])->name('settings.shops');
                Route::get('/settings/units', [ShoppingController::class, 'quantityUnits'])->name('settings.units');
                Route::get('/settings/departments', [ShoppingController::class, 'departments'])->name('settings.departments');
                Route::post('/shops/reorder', [ShoppingController::class, 'reorderShops'])->name('shops.reorder');

                // Shops: the family's stores as first-class pages (aggregated cross-list view + aisles).
                Route::get('/shops', [ShoppingController::class, 'shopsIndex'])->name('shops.index');
                Route::get('/dictionary', [ShoppingController::class, 'dictionary'])->name('dictionary');
                Route::patch('/dictionary', [ShoppingController::class, 'updateDictionary'])->name('dictionary.update');
                Route::delete('/dictionary', [ShoppingController::class, 'forgetDictionary'])->name('dictionary.forget');
                Route::post('/shops', [ShoppingController::class, 'storeShop'])->name('shops.store');
                // Literal before the {shop} wildcard so "none" isn't route-model-bound as a shop id.
                Route::get('/shops/none', [ShoppingController::class, 'shopNone'])->name('shops.none');
                Route::get('/shops/{shop}', [ShoppingController::class, 'shopShow'])->name('shops.show');
                Route::patch('/shops/{shop}', [ShoppingController::class, 'updateShop'])->name('shops.update');
                Route::post('/shops/{shop}/logo', [ShoppingController::class, 'uploadShopLogo'])->name('shops.logo.upload');
                Route::get('/shops/{shop}/logo', [ShoppingController::class, 'shopLogo'])->name('shops.logo');
                Route::delete('/shops/{shop}/logo', [ShoppingController::class, 'deleteShopLogo'])->name('shops.logo.delete');
                Route::post('/shops/{shop}/items', [ShoppingController::class, 'storeShopItem'])->name('shops.items.store');
                Route::get('/shops/{shop}/aisles', [ShoppingController::class, 'shopAisles'])->name('shops.aisles');
                Route::post('/shops/{shop}/aisles/ensure', [ShoppingController::class, 'ensureShopAisles'])->name('shops.aisles.ensure');
                Route::post('/shops/{shop}/aisles/reorder', [ShoppingController::class, 'reorderShopAisles'])->name('shops.aisles.reorder');
                Route::post('/shops/{shop}/aisles/template', [ShoppingController::class, 'applyShopTemplate'])->name('shops.aisles.template');
                Route::post('/shops/{shop}/aisles', [ShoppingController::class, 'storeShopAisle'])->name('shops.aisles.store');
                Route::post('/lists', [ShoppingController::class, 'storeList'])->name('lists.store');
                Route::get('/product-suggestions', [ShoppingController::class, 'productSuggestions'])->name('product-suggestions');
                Route::get('/lists/{list}', [ShoppingController::class, 'show'])->name('show');
                Route::patch('/lists/{list}', [ShoppingController::class, 'updateList'])->name('lists.update');
                Route::post('/lists/{list}/duplicate', [ShoppingController::class, 'duplicateList'])->name('lists.duplicate');
                Route::post('/lists/{list}/clear-bought', [ShoppingController::class, 'clearBought'])->name('lists.clear-bought');
                Route::delete('/lists/{list}', [ShoppingController::class, 'destroyList'])->name('lists.destroy');
                Route::post('/lists/{list}/items', [ShoppingController::class, 'storeItem'])->name('items.store');
                Route::post('/lists/{list}/items/bulk', [ShoppingController::class, 'storeItems'])->name('items.bulk');
                Route::post('/lists/{list}/items/state', [ShoppingController::class, 'setListItemsState'])->name('items.state.list');
                Route::post('/items/state', [ShoppingController::class, 'setItemsState'])->name('items.state');
                Route::post('/lists/{list}/parse', [ShoppingController::class, 'parseVoice'])->middleware('throttle:20,1')->name('parse');
                Route::post('/lists/{list}/paste', [ShoppingController::class, 'parsePaste'])->middleware('throttle:20,1')->name('paste');
                Route::post('/units', [ShoppingController::class, 'storeUnit'])->name('units.store');
                Route::patch('/units/{unit}', [ShoppingController::class, 'updateUnit'])->name('units.update');
                Route::post('/departments/reorder', [ShoppingController::class, 'reorderDepartments'])->name('departments.reorder');
                Route::post('/departments', [ShoppingController::class, 'storeDepartment'])->name('departments.store');
                Route::patch('/departments/{department}', [ShoppingController::class, 'updateDepartment'])->name('departments.update');
                Route::delete('/departments/{department}', [ShoppingController::class, 'destroyDepartment'])->name('departments.destroy');
                Route::patch('/items/{item}', [ShoppingController::class, 'updateItem'])->name('items.update');
                Route::delete('/items/{item}', [ShoppingController::class, 'destroyItem'])->name('items.destroy');

                // Per-shop aisle editor (JSON). Keyed on the list so we derive the store name.
                Route::post('/lists/{list}/aisles/ensure', [ShoppingController::class, 'ensureAisles'])->name('aisles.ensure');
                Route::post('/lists/{list}/aisles/reorder', [ShoppingController::class, 'reorderAisles'])->name('aisles.reorder');
                Route::post('/lists/{list}/aisles/template', [ShoppingController::class, 'applyTemplate'])->name('aisles.template');
                Route::post('/lists/{list}/aisles', [ShoppingController::class, 'storeAisle'])->name('aisles.store');
                Route::patch('/aisles/{aisle}', [ShoppingController::class, 'updateAisle'])->name('aisles.update');
                Route::delete('/aisles/{aisle}', [ShoppingController::class, 'destroyAisle'])->name('aisles.destroy');
            });
    }
}
