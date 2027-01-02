<?php

namespace Modules\Shopping;

use App\Events\ShoppingChanged;
use App\Http\Controllers\Controller;
use App\Models\EntityVisit;
use App\Models\Family;
use App\Models\User;
use App\Support\Media\StoredImage;
use App\Support\Realtime;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Notifications\Notify;
use Modules\Spending\SpendShopping;
use Modules\Wallet\WalletShopping;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShoppingController extends Controller
{
    public function __construct(private ShareAccess $access) {}

    // Module-level settings (e.g. the voice dictation language). The settings themselves are a
    // per-device client preference (localStorage), so the page needs no server payload today.
    // Shopping settings (design S1d): your shops, what new lists start with, the helpers, clean-up, archive.
    public function settings(Request $request): Response
    {
        [$accessible] = $this->accessibleLists($request->user()->id);

        return Inertia::render('shopping/settings', [
            'settings' => ShoppingSetting::current()->only(['default_shop', 'sort', 'bought', 'ai_sort', 'warn_duplicates', 'keep_awake', 'auto_clean', 'clean_after_days']),
            'shops' => ShoppingShop::orderBy('position')->orderBy('name')->pluck('name'),
            'archived' => ShoppingList::whereNotNull('archived_at')->count(),
            'aiEnabled' => AisleGuesser::configured(),
            'lists' => $accessible->count(),
            'unitCount' => ShoppingUnit::whereNull('archived_at')->count(),
            'departmentCount' => $this->departmentCount(),
            'shoppingUi' => ShoppingUi::forUser($request->user()),
        ]);
    }

    public function updateAppearance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'display' => ['sometimes', 'in:list,tile'],
            'grouping' => ['sometimes', 'in:name,shop,department,shop_order'],
            'confirm_purchase' => ['sometimes', 'boolean'],
            'confirm_restore' => ['sometimes', 'boolean'],
        ]);
        foreach (['confirm_purchase', 'confirm_restore'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }
        ShoppingUi::merge($request->user(), $data);

        return back();
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'default_shop' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sort' => ['sometimes', 'in:aisle,az,added'],
            'bought' => ['sometimes', 'in:sink,hide'],
            'ai_sort' => ['sometimes', 'boolean'],
            'warn_duplicates' => ['sometimes', 'boolean'],
            'keep_awake' => ['sometimes', 'boolean'],
            'auto_clean' => ['sometimes', 'boolean'],
            'clean_after_days' => ['sometimes', 'integer', 'in:1,3,7,14,30'],
        ]);
        ShoppingSetting::current()->update($data);

        return back();
    }

    // Your shops (design S1e): every shop with its logo and how many lists use it; drag sets their order.
    public function yourShops(Request $request): Response
    {
        [$accessible] = $this->accessibleLists($request->user()->id);
        $perShop = $accessible->countBy('store');
        $default = ShoppingSetting::current()->default_shop;

        return Inertia::render('shopping/your-shops', [
            'shops' => ShoppingShop::orderBy('position')->orderBy('name')->get()->map(fn (ShoppingShop $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'logo' => $s->logoUrl(),
                'automaticLogo' => $s->automaticLogoUrl(),
                'lists' => $perShop[$s->name] ?? 0,
                'isDefault' => $default !== null && mb_strtolower($default) === mb_strtolower($s->name),
            ])->values(),
        ]);
    }

    // Family custom units: list, create, rename, archive, and restore. Built-in units are not rows.
    public function quantityUnits(): Response
    {
        return Inertia::render('shopping/units', [
            'units' => ShoppingUnit::orderBy('name')->orderBy('id')->get()->map(fn (ShoppingUnit $u) => [
                'id' => $u->id,
                'slug' => $u->slug,
                'name' => $u->name,
                'archived' => $u->archived_at !== null,
            ])->values(),
        ]);
    }

    public function departments(Request $request): Response
    {
        DepartmentCatalog::ensureBuiltins((int) CurrentFamily::id());

        $family = Family::findOrFail(CurrentFamily::id());

        return Inertia::render('shopping/departments', [
            'departments' => $this->departmentPayload(),
            'canManage' => $request->user()->can('manageMembers', $family),
        ]);
    }

    public function reorderShops(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        // BelongsToFamily scopes the query: ids from another family simply don't match.
        foreach (ShoppingShop::whereIn('id', $ids)->get() as $shop) {
            $shop->update(['position' => array_search($shop->id, $ids, true)]);
        }

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------------------------------------
    // Shops: a store name promoted to an entity (icon, rename, aisle owner). A shop page aggregates
    // everything you need at that shop across every list you can reach, grouped by the shop's aisles.
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: Collection<int,ShoppingList>, 1: Collection<int,ShoppingList>} */
    private function accessibleLists(int $userId): array
    {
        $lists = ShoppingList::with(['shareSetting', 'shares'])
            ->whereNull('archived_at')->get()
            ->filter(fn (ShoppingList $l) => $l->visibility() === 'family' || $l->shares->contains('user_id', $userId))
            ->values();

        return [$lists, $lists->keyBy('id')];
    }

    // The shop names an item belongs to: its primary shop (own store, else the list's) plus every
    // "also available at" shop. Deduped, blanks dropped.
    private function itemShops(ShoppingItem $item, Collection $listById): array
    {
        $primary = $item->store ?: ($listById[$item->shopping_list_id]->store ?? null);
        $names = array_merge($primary ? [$primary] : [], $item->alt_stores ?? []);

        return array_values(array_unique(array_filter($names)));
    }

    // Same index page, opened on the Shops tab (used by deep links / the shop page's back button).
    public function shopsIndex(Request $request): Response
    {
        return Inertia::render('shopping/lists', $this->indexPayload($request->user()->id) + ['initialView' => 'shops']);
    }

    public function dictionary(Request $request): Response
    {
        $family = Family::findOrFail(CurrentFamily::id());
        $user = $request->user();

        return Inertia::render('shopping/dictionary', [
            'entries' => class_exists(ProductCategoryMemory::class) ? ProductCategoryMemory::listVisible($user) : [],
            'categories' => collect($this->departmentPayload())->filter(fn (array $row) => ! $row['archived'])->values(),
            'canManage' => $user->can('manageMembers', $family),
        ]);
    }

    public function updateDictionary(Request $request): RedirectResponse
    {
        $family = Family::findOrFail(CurrentFamily::id());
        abort_unless($request->user()->can('manageMembers', $family), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:60'],
        ]);
        abort_unless(
            class_exists(ProductCategoryMemory::class) && ProductCategoryMemory::visibleMemory($data['name'], $request->user()),
            404,
        );
        if (! ProductCategoryMemory::usableCategory($data['category'])) {
            throw ValidationException::withMessages(['category' => Translations::get('shopping.dictionary_category_required')]);
        }
        if (! ProductCategoryMemory::updateRemembered($data['name'], $data['category'])) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.dictionary_missing')]);
        }

        return back();
    }

    public function forgetDictionary(Request $request): RedirectResponse
    {
        $family = Family::findOrFail(CurrentFamily::id());
        abort_unless($request->user()->can('manageMembers', $family), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        abort_unless(
            class_exists(ProductCategoryMemory::class) && ProductCategoryMemory::visibleMemory($data['name'], $request->user()),
            404,
        );
        ProductCategoryMemory::forget($data['name']);

        return back();
    }

    public function shopShow(Request $request, ShoppingShop $shop): Response
    {
        $this->ownShop($shop);
        $user = $request->user();
        [$lists, $listById] = $this->accessibleLists($user->id);
        $aisles = $this->resolveAisles($shop->name); // slug/name/icon, in walk order

        $items = ShoppingItem::whereIn('shopping_list_id', $lists->pluck('id'))
            ->orderBy('position')->orderBy('id')->get()
            ->filter(fn (ShoppingItem $i) => in_array($shop->name, $this->itemShops($i, $listById), true))
            ->map(fn (ShoppingItem $i) => $this->presentItem($i, $listById))->values();

        // Lists the user can add to (edit access), for the "which list" pick when adding here; default
        // to their own most-recent list.
        $editable = $lists->filter(fn (ShoppingList $l) => $this->access->roleFor($user, $l) !== null)->sortByDesc('id')->values();
        $defaultList = $editable->firstWhere('created_by', $user->id) ?? $editable->first();

        return Inertia::render('shopping/shop', [
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'icon' => $shop->icon, 'color' => $shop->color, 'logo' => $shop->logoUrl(), 'automaticLogo' => $shop->automaticLogoUrl(), 'hasCustomLogo' => $shop->hasCustomLogo()],
            'aisles' => $aisles,
            'items' => $items,
            // For the item editor here: all shops (Shops picker) + the lists a new item can go to.
            'shops' => ShoppingShop::orderBy('name')->pluck('name')->values(),
            'lists' => $editable->map(fn (ShoppingList $l) => ['id' => $l->id, 'name' => $l->name])->values(),
            'defaultListId' => $defaultList?->id,
            'units' => $this->customUnits(),
            'departments' => $this->departmentPayload(),
            'members' => $this->familyMembers(),
            'shoppingUi' => ShoppingUi::forUser($request->user()),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    // The "No shop" bucket: every unassigned item (no own store, no list store, no "also at" shop),
    // gathered from every list you can reach. Reuses the shop detail page in `virtual` mode so you can
    // find these items and give them a store. Registered before the /shops/{shop} route so "none"
    // isn't parsed as a shop id.
    public function shopNone(Request $request): Response
    {
        $user = $request->user();
        [$lists, $listById] = $this->accessibleLists($user->id);

        $items = ShoppingItem::whereIn('shopping_list_id', $lists->pluck('id'))
            ->orderBy('position')->orderBy('id')->get()
            ->filter(fn (ShoppingItem $i) => $this->itemShops($i, $listById) === [])
            ->map(fn (ShoppingItem $i) => $this->presentItem($i, $listById))->values();

        $editable = $lists->filter(fn (ShoppingList $l) => $this->access->roleFor($user, $l) !== null)->sortByDesc('id')->values();
        $defaultList = $editable->firstWhere('created_by', $user->id) ?? $editable->first();

        return Inertia::render('shopping/shop', [
            // id 0 + virtual flag: the frontend hides the shop-only bits (rename, aisles, add-at-shop)
            // and localises the title. Name is set client-side (backend does no shopping i18n).
            'shop' => ['id' => 0, 'name' => '', 'icon' => '', 'color' => ''],
            'virtual' => true,
            'aisles' => [],
            'items' => $items,
            'shops' => ShoppingShop::orderBy('name')->pluck('name')->values(),
            'lists' => $editable->map(fn (ShoppingList $l) => ['id' => $l->id, 'name' => $l->name])->values(),
            'defaultListId' => $defaultList?->id,
            'units' => $this->customUnits(),
            'departments' => $this->departmentPayload(),
            'members' => $this->familyMembers(),
            'shoppingUi' => ShoppingUi::forUser($request->user()),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    /** Shape a shopping item for the shop / no-shop detail pages. */
    private function presentItem(ShoppingItem $i, Collection $listById): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'quantity' => $i->quantity,
            'quantityMode' => $i->quantity_mode,
            'quantityAmount' => $i->quantity_amount,
            'quantityUnit' => $i->quantity_unit,
            'department' => $i->department,
            'bought' => $i->bought,
            'boughtAt' => optional($i->bought_at)->toIso8601String(),
            'note' => $i->note,
            'assignedTo' => $i->assigned_to,
            'dueDate' => optional($i->due_date)->toDateString(),
            'store' => $i->store,
            'altStores' => $i->alt_stores ?? [],
            'listId' => $i->shopping_list_id,
            'listName' => $listById[$i->shopping_list_id]->name ?? '',
        ];
    }

    // Create a shop by name (from the Shops tab's "+"). Idempotent on name within the family.
    public function storeShop(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $shop = ShoppingShop::firstOrCreate(['name' => trim($data['name'])]);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        // From Your shops: a new shop asks for its starting aisles straight away (design S1g).
        return $request->boolean('pick_aisles') && $shop->wasRecentlyCreated
            ? redirect()->route('shopping.shops.aisles', [$shop, 'pick' => 1])
            : back();
    }

    public function updateShop(Request $request, ShoppingShop $shop): RedirectResponse
    {
        $this->ownShop($shop);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'icon' => ['sometimes', 'string', 'max:40'],
            'color' => ['sometimes', 'string', 'max:20'],
        ]);

        // Rename cascades the store name everywhere it's referenced so items/lists/aisles stay linked;
        // if a shop with the new name already exists this doubles as a merge (cascade, then delete dup).
        if (array_key_exists('name', $data) && trim($data['name']) !== '' && trim($data['name']) !== $shop->name) {
            $old = $shop->name;
            $new = trim($data['name']);
            ShoppingList::where('store', $old)->update(['store' => $new]);
            ShoppingItem::where('store', $old)->update(['store' => $new]);
            ShoppingAisle::where('store', $old)->update(['store' => $new]);
            foreach (ShoppingItem::whereNotNull('alt_stores')->get() as $it) {
                $alts = $it->alt_stores ?? [];
                if (in_array($old, $alts, true)) {
                    $it->alt_stores = array_values(array_unique(array_map(fn ($a) => $a === $old ? $new : $a, $alts)));
                    $it->save();
                }
            }
            $existing = ShoppingShop::where('name', $new)->where('id', '!=', $shop->id)->first();
            if ($existing) {
                ShoppingAisle::where('store', $new)->update(['shop_id' => $existing->id]);
                $fromId = (int) $shop->id;
                $shop->delete();
                $shop = $existing;
                if (class_exists(WalletShopping::class)) {
                    WalletShopping::reassignShop($fromId, $existing);
                }
                if (class_exists(SpendShopping::class)) {
                    SpendShopping::reassignShop($fromId, $existing);
                }
            } else {
                $shop->name = $new;
            }
        }
        foreach (['icon', 'color'] as $f) {
            if (array_key_exists($f, $data)) {
                $shop->{$f} = $data[$f];
            }
        }
        $shop->save();
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    public function uploadShopLogo(Request $request, ShoppingShop $shop): RedirectResponse
    {
        $this->ownShop($shop);
        $request->validate([
            'photo' => StoredImage::rasterRules(12288, required: true),
            'photo_thumb' => StoredImage::rasterRules(4096),
        ]);
        $previous = $shop->logo_path;
        $shop->forceFill([
            'logo_path' => StoredImage::store($request->file('photo'), $request->file('photo_thumb'), 'shopping/'.CurrentFamily::id().'/shops'),
        ])->save();
        if ($previous && $previous !== $shop->logo_path) {
            StoredImage::delete($previous);
        }
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    public function deleteShopLogo(ShoppingShop $shop): RedirectResponse
    {
        $this->ownShop($shop);
        StoredImage::delete($shop->logo_path);
        $shop->forceFill(['logo_path' => null])->save();
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    public function shopLogo(Request $request, ShoppingShop $shop): StreamedResponse
    {
        $this->ownShop($shop);
        abort_unless($shop->logo_path, 404);

        return StoredImage::response($shop->logo_path, $request->query('v'));
    }

    // Add an item straight from a shop page. It still has to live in a list, so it goes to the chosen
    // list (must be editable) or the user's default list, with this shop preset as its store.
    public function storeShopItem(Request $request, ShoppingShop $shop): RedirectResponse
    {
        $this->ownShop($shop);
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'string', 'max:60'],
            'quantity_mode' => ['nullable', 'in:structured,text'],
            'quantity_amount' => ['nullable', 'string', 'max:24'],
            'quantity_unit' => ['nullable', 'string', 'max:60'],
            'department' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date'],
            'list_id' => ['nullable', 'integer'],
            'alt_stores' => ['nullable', 'array'],
            'alt_stores.*' => ['string', 'max:120'],
            'client_key' => ['nullable', 'string', 'max:64'], // see isReplay()
        ]);

        $list = null;
        if (! empty($data['list_id'])) {
            $candidate = ShoppingList::find($data['list_id']);
            if ($candidate && $this->access->roleFor($user, $candidate) !== null) {
                $list = $candidate;
            }
        }
        $list ??= $this->defaultList($user);
        $this->warnIfDuplicate($request, $list, $data['name']);
        if ($this->isReplay($request)) {
            return back();
        }

        $department = $data['department'] ?? 'other';
        if (($department === null || $department === 'other') && class_exists(ProductCategoryMemory::class)) {
            $remembered = ProductCategoryMemory::rememberedCategory($data['name']);
            if ($remembered) {
                $department = SharedProductCategories::shoppingDepartment((int) CurrentFamily::id(), $remembered);
            }
        }

        $item = $list->items()->make([
            'name' => $data['name'],
            'department' => $department,
            'note' => $data['note'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'store' => $shop->name, // the shop you added from is the primary store
            'alt_stores' => $data['alt_stores'] ?? null,
            'created_by' => $user->id,
        ]);
        Quantity::saveNewItem($item, $this->quantityInput($request, $data));
        if (class_exists(ProductCategoryMemory::class)) {
            ProductCategoryMemory::confirm($item->name, $item->department, null, false, $user);
        }
        ShoppingShop::ensure($shop->name);
        foreach ($data['alt_stores'] ?? [] as $alt) {
            ShoppingShop::ensure($alt);
        }
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    // Soft duplicate warning: an active (unbought) item with the same normalized name is already on the
    // list, so answer with a validation message on `add_anyway` instead of creating. It is NOT a block —
    // the client shows "X is already on this list" with Add anyway (re-posts with add_anyway=1), bump the
    // existing quantity, or cancel. Someone really can want milk on the list twice, so nothing is refused.
    // The PWA queues adds made with no connection and replays them later (resources/js/lib/shopping-outbox.ts).
    // A request can reach us and lose only its response, so the same add may arrive twice: each add carries a
    // client_key, and a key seen in the last day is a replay that must not create a second row. Checked after
    // the duplicate warning so a warned (422) attempt doesn't use up its key. Cache::add is atomic, so two
    // copies racing each other still create one item.
    private function isReplay(Request $request): bool
    {
        $key = $request->input('client_key');

        return is_string($key) && $key !== '' && ! Cache::add("shopping-add:{$request->user()->id}:{$key}", true, now()->addDay());
    }

    private function warnIfDuplicate(Request $request, ShoppingList $list, string $name): void
    {
        // "Warn about duplicates" off in Shopping settings: just add it.
        if ($request->boolean('add_anyway') || ! ShoppingSetting::current()->warn_duplicates) {
            return;
        }
        if ($dup = ShoppingItem::activeDuplicate($list, $name)) {
            throw ValidationException::withMessages([
                'add_anyway' => strtr(Translations::get('shopping.already_on_list'), [':name' => $dup->name]),
            ]);
        }
    }

    // The user's default grocery list. Lives on the model now (ShoppingList::defaultFor) so the Inventory
    // replenishment loop can reuse the exact same "where do loose items land" rule instead of duplicating it.
    private function defaultList(User $user): ShoppingList
    {
        return ShoppingList::defaultFor($user);
    }

    // Shop-scoped aisle editing (the shop's "settings"). Same store-name-keyed logic as the list
    // editor, but addressed by shop and stamping shop_id on the rows.
    // A shop's aisles (design S1f): where it started from (S1g sheet to switch), its aisles in walking order with
    // how many items each holds, add / rename / reorder. Opens with the template sheet up for a new shop (?pick=1).
    public function shopAisles(Request $request, ShoppingShop $shop): Response
    {
        $this->ownShop($shop);
        $this->materializeAisles($shop->name);
        ShoppingAisle::where('store', $shop->name)->whereNull('shop_id')->update(['shop_id' => $shop->id]);
        // Items at this shop (its own store, or the list's when the item has none), per aisle.
        $listIds = ShoppingList::where('store', $shop->name)->pluck('id');
        $counts = ShoppingItem::where(fn ($q) => $q->where('store', $shop->name)
            ->orWhere(fn ($q) => $q->whereNull('store')->whereIn('shopping_list_id', $listIds)))
            ->selectRaw('department, count(*) as n')->groupBy('department')->pluck('n', 'department');
        $names = fn (string $key) => array_map(fn ($a) => StoreTemplates::displayName($a[0], $a[1], $key), StoreTemplates::TEMPLATES[$key]);

        return Inertia::render('shopping/shop-aisles', [
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'logo' => $shop->logoUrl(), 'template' => $shop->template ?? 'grocery'],
            'aisles' => array_map(fn ($a) => $a + ['items' => (int) ($counts[$a['slug']] ?? 0)], $this->aisleListJson($shop->name)),
            'templates' => array_map(fn ($o) => $o + ['names' => $names($o['key'])], StoreTemplates::options()),
            'suggested' => StoreTemplates::guess($shop->name, $shop->brand),
            'pick' => $request->boolean('pick'),
            'available' => $this->departmentsNotOnShop($shop->name),
        ]);
    }

    public function ensureShopAisles(ShoppingShop $shop): JsonResponse
    {
        $this->ownShop($shop);
        $this->materializeAisles($shop->name);
        ShoppingAisle::where('store', $shop->name)->whereNull('shop_id')->update(['shop_id' => $shop->id]);

        return response()->json(['store' => $shop->name, 'aisles' => $this->aisleListJson($shop->name), 'templates' => StoreTemplates::options()]);
    }

    public function storeShopAisle(Request $request, ShoppingShop $shop): JsonResponse
    {
        $this->ownShop($shop);
        $data = $request->validate([
            'name' => ['required_without:slug', 'nullable', 'string', 'max:60'],
            'icon' => ['required_without:slug', 'nullable', 'string', 'max:40'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);
        $this->materializeAisles($shop->name);
        if (! empty($data['slug'])) {
            $dept = ShoppingDepartment::where('slug', $data['slug'])->whereNull('archived_at')->firstOrFail();
            $this->attachDepartment($shop->name, $dept, $shop->id);
        } else {
            $this->placeAisle($shop->name, (string) $data['name'], (string) $data['icon'], $shop->id);
        }
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($shop->name)]);
    }

    public function reorderShopAisles(Request $request, ShoppingShop $shop): JsonResponse
    {
        $this->ownShop($shop);
        $data = $request->validate(['slugs' => ['required', 'array'], 'slugs.*' => ['string']]);
        foreach (array_values($data['slugs']) as $i => $slug) {
            ShoppingAisle::where('store', $shop->name)->where('slug', $slug)->update(['position' => $i]);
        }
        DepartmentCatalog::syncShop((int) CurrentFamily::id(), $shop->name);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($shop->name)]);
    }

    public function applyShopTemplate(Request $request, ShoppingShop $shop): JsonResponse
    {
        $this->ownShop($shop);
        $data = $request->validate(['template' => ['required', 'in:'.implode(',', array_keys(StoreTemplates::TEMPLATES))]]);
        ShoppingAisle::where('store', $shop->name)->delete();
        $shop->update(['template' => $data['template']]);
        foreach (StoreTemplates::TEMPLATES[$data['template']] as $i => [$slug, $name, $icon]) {
            $aisle = ShoppingAisle::create(['store' => $shop->name, 'slug' => $slug, 'name' => $name, 'icon' => $icon, 'position' => $i]);
            $aisle->shop_id = $shop->id;
            $aisle->save();
            DepartmentCatalog::adopt($aisle);
        }
        DepartmentCatalog::syncShop((int) CurrentFamily::id(), $shop->name);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($shop->name)]);
    }

    // The shopping index is one page with a Lists / Shops tab switched client-side; both routes render
    // it with the same payload, differing only in which tab opens first.
    public function index(Request $request): Response
    {
        return Inertia::render('shopping/lists', $this->indexPayload($request->user()->id) + ['initialView' => 'lists']);
    }

    private function indexPayload(int $userId): array
    {
        $lists = ShoppingList::query()
            ->withCount([
                'items',
                'items as bought_count' => fn ($q) => $q->where('bought', true),
            ])
            ->with(['shareSetting', 'shares', 'items:id,shopping_list_id,assigned_to'])
            ->orderBy('position')
            ->latest()
            ->get()
            // BelongsToFamily already limits to the current family; `family`-visibility lists are
            // visible to every member, `invited`/`private` need an explicit share row.
            ->filter(fn (ShoppingList $l) => $l->visibility() === 'family' || $l->shares->contains('user_id', $userId))
            ->values();

        // Assignee avatars shown on each list card: distinct members items are assigned to.
        $memberNames = Family::findOrFail(CurrentFamily::id())->members->pluck('name', 'id');

        // Shops + per-shop unbought counts across accessible lists (drives the Shops tab).
        [$accessible, $listById] = $this->accessibleLists($userId);
        $counts = [];
        $needs = []; // shop => names of the (active) lists waiting on it, for the Shops tab's second line (S1b)
        $lastTrip = []; // shop => the last day something was ticked there ("Last trip 12 Oct")
        $noShopCount = 0; // unbought items that belong to no shop at all -> the "No shop" bucket
        $items = ShoppingItem::whereIn('shopping_list_id', $accessible->pluck('id'))
            ->where(fn ($q) => $q->where('bought', false)->orWhereNotNull('bought_at'))
            ->get(['id', 'shopping_list_id', 'store', 'alt_stores', 'bought', 'bought_at']);
        foreach ($items as $i) {
            $shops = $this->itemShops($i, $listById);
            if ($i->bought) {
                foreach ($shops as $name) {
                    $lastTrip[$name] = max($lastTrip[$name] ?? $i->bought_at, $i->bought_at);
                }

                continue;
            }
            if ($shops === []) {
                $noShopCount++;

                continue;
            }
            foreach ($shops as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
                $needs[$name][$i->shopping_list_id] = $listById[$i->shopping_list_id]->name;
            }
        }

        return [
            'lists' => $lists->map(fn (ShoppingList $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'store' => $l->store,
                'color' => $l->color,
                'icon' => $l->icon,
                'itemCount' => $l->items_count,
                'boughtCount' => $l->bought_count,
                'archived' => $l->archived_at !== null,
                'visibility' => $l->visibility(),
                'members' => $l->items->pluck('assigned_to')->filter()->unique()->values()
                    ->map(fn ($id) => ['id' => $id, 'name' => $memberNames[$id] ?? '?'])->all(),
            ])->values(),
            // Distinct stores already in use, offered as chips on the New List screen.
            'stores' => ShoppingList::whereNotNull('store')->distinct()->orderBy('store')->pluck('store')->values(),
            // In the family's order (drag in Your shops, S1e), then A-Z.
            'shops' => ShoppingShop::orderBy('position')->orderBy('name')->get()->map(fn (ShoppingShop $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'icon' => $s->icon,
                'color' => $s->color,
                'logo' => $s->logoUrl(),
                'automaticLogo' => $s->automaticLogoUrl(),
                'lists' => array_values($needs[$s->name] ?? []),
                'lastTrip' => isset($lastTrip[$s->name]) ? $lastTrip[$s->name]->toDateString() : null,
                'toBuy' => $counts[$s->name] ?? 0,
            ])->values(),
            'noShopCount' => $noShopCount,
            // New lists start with the family's default shop (Shopping settings).
            'defaultShop' => ShoppingSetting::current()->default_shop,
        ];
    }

    // Build the ShareState the core ShareSheet expects (visibility, per-member roles, public link).
    private function shareState(ShoppingList $list, Family $family): array
    {
        $visibility = $list->visibility();
        $sharesByUser = $list->shares->keyBy('user_id');
        $link = $list->shareLinks()->first();

        return [
            'type' => 'shopping_list',
            'id' => $list->id,
            'visibility' => $visibility,
            'canManage' => $this->access->canManage(request()->user(), $list),
            'members' => $family->members->map(function ($m) use ($sharesByUser, $visibility) {
                $explicit = $sharesByUser->get($m->id)?->role;

                return [
                    'id' => $m->id,
                    'name' => $m->name,
                    'role' => $explicit ?? ($visibility === 'family' ? 'editor' : null),
                    'isOwner' => $explicit === 'owner',
                ];
            })->values(),
            'link' => $link ? ['id' => $link->id, 'token' => $link->token, 'url' => route('share.public', $link->token)] : null,
        ];
    }

    // Copy a list and its items (reset to unbought) into a fresh list the current user owns.
    public function duplicateList(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->canView($request->user(), $list), 403);

        $copy = ShoppingList::create([
            'name' => $list->name.' (copy)',
            'store' => $list->store,
            'color' => $list->color,
            'icon' => $list->icon,
            'sort' => $list->sort,
            'bought' => $list->bought,
            'clean_after_days' => $list->clean_after_days,
            'created_by' => $request->user()->id,
        ]);
        $copy->shares()->create(['user_id' => $request->user()->id, 'role' => 'owner']);

        foreach ($list->items()->orderBy('position')->get() as $item) {
            $copy->items()->create([
                'name' => $item->name,
                'quantity' => $item->quantity,
                'quantity_amount' => $item->quantity_amount,
                'quantity_unit' => $item->quantity_unit,
                'quantity_mode' => $item->quantity_mode,
                'department' => $item->department,
                'note' => $item->note,
                'assigned_to' => $item->assigned_to,
                'position' => $item->position,
                'created_by' => $request->user()->id,
            ]);
        }

        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return to_route('shopping.show', $copy);
    }

    public function storeList(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'store' => ['nullable', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:20'],
            'icon' => ['nullable', 'string', 'max:20'],
            'visibility' => ['nullable', 'in:family,invited,private'],
        ]);

        // Creator owns the share; store promoted to a shop; `family` visibility unless narrowed. See createFor().
        $list = ShoppingList::createFor($request->user(), $data, $data['visibility'] ?? null);

        Notify::toAccessOf($list, 'shopping', $request->user()->id, 'New shopping list', "{$request->user()->name} started: {$list->name}", route('shopping.show', $list, false));
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return to_route('shopping.show', $list);
    }

    public function show(Request $request, ShoppingList $list): Response
    {
        abort_unless($this->access->canView($request->user(), $list) || $list->created_by === $request->user()->id, 403);
        // Self-heal lists created before an owner share existed. Idempotent.
        if (! $list->shares()->where('role', 'owner')->exists()) {
            $list->shares()->firstOrCreate(['user_id' => $list->created_by], ['role' => 'owner']);
        }
        abort_unless($this->access->canView($request->user(), $list), 403);

        // Mark this list as "just opened" for the dashboard's Pick-up-where-you-left-off.
        EntityVisit::record('shopping_list', $list->id);

        $family = Family::findOrFail(CurrentFamily::id());
        // Only members who can reach the list are assignable ("For"): everyone for `family`
        // visibility, otherwise just those with a share. No point assigning an item to someone who
        // can't see the list.
        $shared = $list->shares->pluck('user_id');
        $members = $family->members
            ->filter(fn ($m) => $list->visibility() === 'family' || $shared->contains($m->id))
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->values();

        $items = $list->items()->orderBy('position')->orderBy('id')->get();
        $familyStores = ShoppingList::whereNotNull('store')->distinct()->orderBy('store')->pluck('store')->values();

        // Every shop this list touches (default + item primaries + item alternatives) plus the family's
        // known shops, so grouping and the item store picker have each shop's aisles on hand. Keyed by
        // shop name; a brand-new store the client types falls back to `defaultAisles`.
        $storeNames = collect([$list->store])
            ->merge($items->pluck('store'))
            ->merge($items->pluck('alt_stores')->flatten())
            ->merge($familyStores)
            ->filter()->unique()->values();
        $shops = ShoppingShop::orderBy('position')->orderBy('name')->get();
        $aislesByStore = [];
        foreach ($storeNames as $s) {
            $aislesByStore[$s] = $this->resolveAisles($s);
        }

        return Inertia::render('shopping/list', [
            'list' => [
                'id' => $list->id,
                'name' => $list->name,
                'store' => $list->store, // the list's default store, pre-selected for new items
                'color' => $list->color,
                'icon' => $list->icon,
                'archived' => $list->archived_at !== null,
                'visibility' => $list->visibility(),
                // The list's own List settings (S2b); null = follow `defaults` below.
                'sort' => $list->sort,
                'bought' => $list->bought,
                'cleanAfterDays' => $list->clean_after_days,
            ],
            // The family's Shopping settings a list follows until it picks its own; 0 days = auto-clean off.
            'defaults' => (function () {
                $s = ShoppingSetting::current();

                return ['sort' => $s->sort, 'bought' => $s->bought, 'cleanAfterDays' => $s->auto_clean ? $s->clean_after_days : 0];
            })(),
            // Reuse the core sharing UI (ShareSheet); shopping lists are registered as `shopping_list`.
            'share' => $this->shareState($list, $family),
            // Distinct stores the family already uses (aisle keys, grouping).
            'stores' => $familyStores,
            // Every shop the family has, in the family's order (Your shops), for the item editor's Shops picker
            // (superset of `stores`) and List settings' Default shop.
            'shops' => $shops->pluck('name')->values(),
            // name => logo URL (or null), for the shop rows in List settings.
            'shopLogos' => $shops->mapWithKeys(fn (ShoppingShop $s) => [$s->name => $s->logoUrl()]),
            'items' => $items->map(fn (ShoppingItem $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'quantity' => $i->quantity,
                'quantityMode' => $i->quantity_mode,
                'quantityAmount' => $i->quantity_amount,
                'quantityUnit' => $i->quantity_unit,
                'department' => $i->department,
                'bought' => $i->bought,
                'boughtAt' => optional($i->bought_at)->toIso8601String(),
                'note' => $i->note,
                'assignedTo' => $i->assigned_to,
                'dueDate' => optional($i->due_date)->toDateString(),
                'store' => $i->store,                 // primary shop (null => inherits the list store)
                'altStores' => $i->alt_stores ?? [],  // also-available-at shops
                'inventoryProductId' => $i->inventory_product_id,
            ])->values(),
            'inventoryProducts' => ShoppingInventoryLink::catalogFor($request->user()),
            'members' => $members,
            // Each shop's aisles (custom rows or the default Grocery fallback) drive the grouping and the
            // item's department chips. Grouping is store -> aisle now that items can span shops.
            'aislesByStore' => $aislesByStore,
            'defaultAisles' => $this->resolveAisles(null),
            'units' => $this->customUnits(),
            'departments' => $this->departmentPayload(),
            'shoppingUi' => ShoppingUi::forUser($request->user()),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function updateList(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'store' => ['sometimes', 'nullable', 'string', 'max:120'],
            'color' => ['sometimes', 'string', 'max:20'],
            'icon' => ['sometimes', 'string', 'max:20'],
            'archived' => ['sometimes', 'boolean'],
            'visibility' => ['sometimes', 'in:family,invited,private'],
            // List settings (S2b/S2c): null puts the list back on the family default.
            'sort' => ['sometimes', 'nullable', 'in:aisle,az,added'],
            'bought' => ['sometimes', 'nullable', 'in:sink,hide'],
            'clean_after_days' => ['sometimes', 'nullable', 'integer', 'in:0,1,3,7,14,30'],
        ]);

        if (array_key_exists('archived', $data)) {
            $list->archived_at = $data['archived'] ? now() : null;
        }
        $list->fill(array_intersect_key($data, array_flip(['name', 'store', 'color', 'icon', 'sort', 'bought', 'clean_after_days'])))->save();

        // Promote the list's store to a real shop so it gets a card in the Shops tab and the items that
        // inherit it (own store null) are reachable there, not stranded in the "No shop" bucket.
        if (array_key_exists('store', $data)) {
            ShoppingShop::ensure($data['store']);
        }

        if (array_key_exists('visibility', $data)) {
            $list->setVisibility($data['visibility']);
        }

        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    /**
     * "Clear N bought items now" (S2c): what auto-clean would do later, right away. Into Recently deleted like
     * auto-clean, through the model one by one so SoftDeletes + CascadesTrash keep restore working.
     */
    public function clearBought(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);

        $list->items()->where('bought', true)->get()->each->delete();
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    public function destroyList(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->canView($request->user(), $list), 403);
        abort_unless($list->created_by === $request->user()->id, 403);
        // Notify BEFORE delete — recipients are derived from the list's shares/visibility.
        Notify::toAccessOf($list, 'shopping', $request->user()->id, 'Shopping', "{$request->user()->name} deleted list: {$list->name}", route('shopping.index', [], false));
        $list->delete();
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return to_route('shopping.index');
    }

    public function storeItem(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'string', 'max:60'],
            'quantity_mode' => ['nullable', 'in:structured,text'],
            'quantity_amount' => ['nullable', 'string', 'max:24'],
            'quantity_unit' => ['nullable', 'string', 'max:60'],
            // Aisles are per-shop and dynamic now, so accept any slug; the client only offers the
            // shop's aisles, and the list groups unknown slugs under a catch-all "Other".
            'department' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'integer'],
            'due_date' => ['nullable', 'date'],
            'store' => ['nullable', 'string', 'max:120'],           // primary shop; null => inherit list store
            'alt_stores' => ['nullable', 'array'],                  // also-available-at shops
            'alt_stores.*' => ['string', 'max:120'],
            'client_key' => ['nullable', 'string', 'max:64'], // see isReplay()
            'inventory_product_id' => ['nullable', 'integer'],
            'update_remembered_category' => ['sometimes', 'boolean'],
        ]);
        $this->warnIfDuplicate($request, $list, $data['name']);
        if ($this->isReplay($request)) {
            return back();
        }

        $productId = ShoppingInventoryLink::resolve($data['inventory_product_id'] ?? null, $request->user());
        $department = $data['department'] ?? null;
        $remembered = class_exists(ProductCategoryMemory::class)
            ? ProductCategoryMemory::rememberedCategory($data['name'])
            : null;
        if (($department === null || $department === 'other') && $remembered) {
            $department = SharedProductCategories::shoppingDepartment((int) CurrentFamily::id(), $remembered);
        }
        if (($department === null || $department === 'other') && $productId && class_exists(InventoryProduct::class)) {
            $linked = InventoryProduct::query()->where('id', $productId)->first();
            if ($linked?->category) {
                $department = SharedProductCategories::shoppingDepartment((int) CurrentFamily::id(), $linked->category);
            }
        }

        $item = $list->items()->make([
            'name' => $data['name'],
            'department' => $department ?? 'other',
            'note' => $data['note'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'store' => $data['store'] ?? null,
            'alt_stores' => $data['alt_stores'] ?? null,
            'created_by' => $request->user()->id,
            'inventory_product_id' => $productId,
        ]);
        Quantity::saveNewItem($item, $this->quantityInput($request, $data));
        if (class_exists(ProductCategoryMemory::class)) {
            ProductCategoryMemory::confirm(
                $item->name,
                $item->department,
                $productId,
                $request->boolean('update_remembered_category'),
                $request->user(),
            );
        }

        // Promote any newly-typed store name to a shop so it shows in the Shops list.
        ShoppingShop::ensure($data['store'] ?? null);
        foreach ($data['alt_stores'] ?? [] as $alt) {
            ShoppingShop::ensure($alt);
        }

        Notify::toAccessOf($list, 'shopping', $request->user()->id, $list->name, "{$request->user()->name} added: {$data['name']}", route('shopping.show', $list, false));
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    // Voice/AI: turn a spoken brain-dump into aisle-sorted items for the review screen. Returns plain
    // JSON (not an Inertia redirect) because the client shows the parsed items for editing, then bulk-
    // adds them. 404 when Gemini isn't configured, so the client falls back to a naive local split.
    public function parseVoice(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless(GroceryParser::configured(), 404);
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $data = $request->validate(['transcript' => ['required', 'string', 'max:2000']]);

        try {
            // Sort into THIS shop's aisles (e.g. plumbing/electrical for a bricolage run), not the default.
            $items = (new GroceryParser($this->aisleSlugs($list->store)))->parse($data['transcript']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['items' => ShoppingItem::flagOnList($list, ShoppingItem::dedupeNames($items))]);
    }

    // Paste a block of text (a list copied from WhatsApp / notes / another chat) and get candidate
    // items back for the review screen. Always answers: the naive line/comma split needs no AI; when
    // Gemini is configured the cleaned lines go through it for aisles + tidier quantities, falling back
    // to the naive result if the model call fails, so paste never depends on the AI being up.
    public function parsePaste(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $data = $request->validate(['text' => ['required', 'string', 'max:5000']]);

        $items = GroceryParser::splitPasted($data['text']);
        if ($items !== [] && GroceryParser::configured()) {
            try {
                // Feed the de-noised lines (qty folded back in) so the model sorts aisles, not bullets.
                $lines = array_map(fn ($i) => trim(($i['quantity'] ? $i['quantity'].' ' : '').$i['name']), $items);
                $items = (new GroceryParser($this->aisleSlugs($list->store)))->parse(implode("\n", $lines)) ?: $items;
            } catch (\RuntimeException) {
                // keep the naive split
            }
        }

        // Same name twice in one paste ("milk" on two lines) reviews as one row; rows already on the list
        // are tagged (on_list) for the review screen but kept — a real repeat is legit, the user decides.
        return response()->json(['items' => ShoppingItem::flagOnList($list, ShoppingItem::dedupeNames($items))]);
    }

    // Bulk-insert reviewed voice/AI items into the list in one go.
    public function storeItems(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'string', 'max:60'],
            'items.*.department' => ['nullable', 'string', 'max:60'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $list->addItems($request->user(), $data['items']);
        if (class_exists(ProductCategoryMemory::class)) {
            foreach ($data['items'] as $item) {
                ProductCategoryMemory::confirm((string) $item['name'], $item['department'] ?? 'other', null, false, $request->user());
            }
        }

        return back();
    }

    public function productSuggestions(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $user = $request->user();
        $includeCatalog = class_exists(ProductCategoryMemory::class) && ProductCategoryMemory::inventoryVisible($user);

        return response()->json([
            'items' => class_exists(ProductCategoryMemory::class)
                ? ProductCategoryMemory::suggest($query, $user, $includeCatalog)
                : [],
            'match' => $query === '' || ! class_exists(ProductCategoryMemory::class)
                ? null
                : ProductCategoryMemory::lookup($query, $user, $includeCatalog),
        ]);
    }

    // Desired bought state for many items on one list. Duplicates are ignored. Any stale,
    // deleted, or cross-list id rejects the whole batch before a row is written.
    public function setListItemsState(Request $request, ShoppingList $list): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'bought' => ['required', 'boolean'],
        ]);

        app(ShoppingBulkState::class)->apply($request->user(), $data['ids'], $request->boolean('bought'), $list);

        return back();
    }

    // Same operation for the shop page, where the visible items can belong to more than one list.
    public function setItemsState(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'bought' => ['required', 'boolean'],
        ]);

        app(ShoppingBulkState::class)->apply($request->user(), $data['ids'], $request->boolean('bought'));

        return back();
    }

    public function updateItem(Request $request, ShoppingItem $item): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $item->list) !== null, 403);

        // +1 / -1 is applied to the stored quantity under a row lock. The client does not send the next string,
        // so two devices stepping the same item cannot overwrite each other with a stale value.
        if ($request->exists('quantity_step')) {
            $delta = $request->input('quantity_step');
            if (! in_array($delta, [-1, 1], true)) {
                throw ValidationException::withMessages(['quantity_step' => Translations::get('shopping.quantity_fixed')]);
            }
            Quantity::applyStep($item, $delta);
            Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

            return back();
        }

        // Bought changes lock the row first. A second purchase of an item that is already bought
        // leaves bought_at alone. A restore of an item that is already on the list is the same.
        $wasBought = (bool) $item->bought;
        if (! $request->hasAny(['name', 'quantity', 'quantity_mode', 'quantity_amount', 'quantity_unit', 'department', 'note', 'assigned_to', 'due_date', 'bought', 'store', 'alt_stores', 'inventory_product_id'])) {
            DB::transaction(function () use ($item, &$wasBought) {
                $locked = $this->lockItem($item);
                $wasBought = (bool) $locked->bought;
                $locked->update(['bought' => ! $wasBought]);
                $item->setRawAttributes($locked->getAttributes(), true);
                $item->exists = true;
                $item->syncOriginal();
            });
        } else {
            $data = $request->validate([
                'name' => ['sometimes', 'string', 'max:255'],
                'quantity' => ['sometimes', 'nullable', 'string', 'max:60'],
                'quantity_mode' => ['sometimes', 'nullable', 'in:structured,text'],
                'quantity_amount' => ['sometimes', 'nullable', 'string', 'max:24'],
                'quantity_unit' => ['sometimes', 'nullable', 'string', 'max:60'],
                'department' => ['sometimes', 'string', 'max:60'],
                'note' => ['sometimes', 'nullable', 'string', 'max:255'],
                'assigned_to' => ['sometimes', 'nullable', 'integer'],
                'due_date' => ['sometimes', 'nullable', 'date'],
                'bought' => ['sometimes', 'boolean'],
                'store' => ['sometimes', 'nullable', 'string', 'max:120'],
                'alt_stores' => ['sometimes', 'nullable', 'array'],
                'alt_stores.*' => ['string', 'max:120'],
                // The item editor sends this. False means the person did not touch the quantity,
                // so a newer quantity from the stepper must be left alone. Absent means the caller
                // (API or MCP) is setting the fields it sent on purpose.
                'quantity_changed' => ['sometimes', 'boolean'],
                'inventory_product_id' => ['sometimes', 'nullable', 'integer'],
            ]);
            if ($request->exists('quantity_changed') && ! $request->boolean('quantity_changed')) {
                unset($data['quantity'], $data['quantity_mode'], $data['quantity_amount'], $data['quantity_unit']);
            }
            DB::transaction(function () use ($item, &$data, &$wasBought, $request) {
                $locked = $this->lockItem($item);
                $item->setRawAttributes($locked->getAttributes(), true);
                $item->exists = true;
                $item->syncOriginal();
                $wasBought = (bool) $item->bought;
                if (array_key_exists('bought', $data) && (bool) $item->bought === (bool) $data['bought']) {
                    unset($data['bought']);
                }
                $item->fill(array_intersect_key($data, array_flip(['name', 'department', 'note', 'assigned_to', 'due_date', 'bought', 'store', 'alt_stores'])));
                if (array_key_exists('inventory_product_id', $data)) {
                    $item->inventory_product_id = ShoppingInventoryLink::resolve($data['inventory_product_id'], $request->user());
                }
                Quantity::saveItem($item, $data);
            });
            ShoppingShop::ensure($data['store'] ?? null);
            foreach ($data['alt_stores'] ?? [] as $alt) {
                ShoppingShop::ensure($alt);
            }
        }

        // "Shopping done" ping + the `shopping.item.bought` hook (Inventory's replenishment loop listens),
        // shared with the MCP tools. Hook fires only on the false -> true edge. See ShoppingItem::settleBought.
        $item->settleBought($wasBought, $request->user());

        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    private function lockItem(ShoppingItem $item): ShoppingItem
    {
        $locked = ShoppingItem::query()->whereKey($item->id)->lockForUpdate()->first();
        abort_unless($locked, 404);

        return $locked;
    }

    public function destroyItem(Request $request, ShoppingItem $item): RedirectResponse
    {
        abort_unless($this->access->roleFor($request->user(), $item->list) !== null, 403);
        $list = $item->list;
        $name = $item->name;
        $item->delete();

        Notify::toAccessOf($list, 'shopping', $request->user()->id, $list->name, "{$request->user()->name} removed: {$name}", route('shopping.show', $list, false));
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return back();
    }

    // ---------------------------------------------------------------------------------------------
    // Aisles: per-shop, keyed by the list's free-text store name. Shared family config (behind the
    // `family` + `module:shopping` middleware), so any family member may edit; the BelongsToFamily
    // scope keeps other families out. The editor opens from a list, so endpoints take the list and
    // derive its store. A shop with no rows uses the default Grocery set until it is edited.
    // ---------------------------------------------------------------------------------------------

    /** @return Collection<int, ShoppingAisle> */
    // {shop} route binding runs before the `family` middleware sets the tenant (BelongsToFamily's scope isn't on
    // yet), so another family's shop would resolve: every {shop} endpoint checks it's the active family's.
    private function ownShop(ShoppingShop $shop): void
    {
        abort_unless((int) $shop->family_id === (int) CurrentFamily::id(), 404);
    }

    private function aisleRows(?string $store)
    {
        return ShoppingAisle::where('store', (string) $store)->orderBy('position')->orderBy('id')->get();
    }

    /** This shop's aisles as {slug,name,icon}, falling back to the default Grocery set. */
    private function resolveAisles(?string $store): array
    {
        // Built-in names are localised for display only (see StoreTemplates::displayName); AisleGuesser
        // calls ShoppingAisle::resolve directly and keeps the English names for its AI prompt.
        $template = $this->shopTemplate($store);

        return array_map(
            fn (array $a) => [...$a, 'name' => StoreTemplates::displayName($a['slug'], $a['name'], $template)],
            ShoppingAisle::resolve($store, (int) CurrentFamily::id()),
        );
    }

    private function aisleSlugs(?string $store): array
    {
        return array_column(
            array_filter($this->resolveAisles($store), fn (array $a) => empty($a['archived'])),
            'slug',
        );
    }

    // Persist the default set for a shop that only has the virtual fallback, so its aisles become
    // editable rows. No-op once the shop has custom rows.
    private function materializeAisles(?string $store): void
    {
        if ($this->aisleRows($store)->isNotEmpty()) {
            return;
        }
        foreach (StoreTemplates::default() as $i => [$slug, $name, $icon]) {
            $aisle = ShoppingAisle::create(['store' => (string) $store, 'slug' => $slug, 'name' => $name, 'icon' => $icon, 'position' => $i]);
            DepartmentCatalog::adopt($aisle);
        }
    }

    private function aisleListJson(?string $store): array
    {
        $template = $this->shopTemplate($store);

        return $this->aisleRows($store)
            ->map(fn (ShoppingAisle $a) => ['id' => $a->id, 'slug' => $a->slug, 'name' => StoreTemplates::displayName($a->slug, $a->name, $template), 'icon' => $a->icon, 'position' => $a->position])
            ->values()->all();
    }

    // Which shop's aisles an editor request targets. A list spans several shops now, so the client
    // says which one; falls back to the list's default store.
    private function familyMembers(): array
    {
        return Family::find(CurrentFamily::id())?->members->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->values()->all() ?? [];
    }

    private function shopTemplate(?string $store): ?string
    {
        if ($store === null || $store === '') {
            return null;
        }
        $template = ShoppingShop::where('name', $store)->value('template');

        return is_string($template) && $template !== '' ? $template : null;
    }

    private function aisleStore(Request $request, ShoppingList $list): ?string
    {
        return $request->filled('store') ? (string) $request->input('store') : $list->store;
    }

    // Editor opens: materialize the fallback into editable rows, then return them + template options.
    public function ensureAisles(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $store = $this->aisleStore($request, $list);
        $this->materializeAisles($store);

        return response()->json([
            'store' => $store,
            'aisles' => $this->aisleListJson($store),
            'templates' => StoreTemplates::options(),
        ]);
    }

    public function storeAisle(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'icon' => ['required', 'string', 'max:40']]);
        $store = $this->aisleStore($request, $list);
        $this->materializeAisles($store);
        $this->placeAisle($store, $data['name'], $data['icon']);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($store)]);
    }

    public function updateAisle(Request $request, ShoppingAisle $aisle): JsonResponse
    {
        // Route-model binding runs before the `family` middleware sets the tenant, so it is not
        // family-scoped. Guard explicitly: the aisle must belong to the caller's active family.
        abort_unless((int) $aisle->family_id === (int) CurrentFamily::id(), 404);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'icon' => ['sometimes', 'string', 'max:40'],
        ]);
        // The editor shows built-in names translated; saving that field untouched (blur) must not
        // overwrite the stored English name with the translation, or it would stop following the locale.
        if (($data['name'] ?? null) === StoreTemplates::displayName($aisle->slug, $aisle->name)) {
            unset($data['name']);
        }
        $fallback = $aisle->slug === DepartmentCatalog::FALLBACK || $aisle->catalog_slug === DepartmentCatalog::FALLBACK;
        if ($fallback && (isset($data['name']) || isset($data['icon']))) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_protected')]);
        }
        $aisle->update($data);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($aisle->store)]);
    }

    public function destroyAisle(Request $request, ShoppingAisle $aisle): JsonResponse
    {
        abort_unless((int) $aisle->family_id === (int) CurrentFamily::id(), 404);
        if ($aisle->slug === DepartmentCatalog::FALLBACK || $aisle->catalog_slug === DepartmentCatalog::FALLBACK) {
            throw ValidationException::withMessages(['aisle' => Translations::get('shopping.department_protected')]);
        }
        $store = $aisle->store;
        $familyId = (int) $aisle->family_id;
        $aisle->delete();
        DepartmentCatalog::syncShop($familyId, (string) $store);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($store)]);
    }

    // Reorder a shop's aisles to the given slug order (drives the walk order in the list + focus mode).
    public function reorderAisles(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $data = $request->validate(['slugs' => ['required', 'array'], 'slugs.*' => ['string']]);
        $store = $this->aisleStore($request, $list);

        foreach (array_values($data['slugs']) as $i => $slug) {
            ShoppingAisle::where('store', (string) $store)->where('slug', $slug)->update(['position' => $i]);
        }
        DepartmentCatalog::syncShop((int) CurrentFamily::id(), (string) $store);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($store)]);
    }

    // Replace this shop's aisles with a starter template.
    public function applyTemplate(Request $request, ShoppingList $list): JsonResponse
    {
        abort_unless($this->access->roleFor($request->user(), $list) !== null, 403);
        $data = $request->validate(['template' => ['required', 'in:'.implode(',', array_keys(StoreTemplates::TEMPLATES))]]);
        $store = $this->aisleStore($request, $list);

        ShoppingAisle::where('store', (string) $store)->delete();
        foreach (StoreTemplates::TEMPLATES[$data['template']] as $i => [$slug, $name, $icon]) {
            $aisle = ShoppingAisle::create(['store' => (string) $store, 'slug' => $slug, 'name' => $name, 'icon' => $icon, 'position' => $i]);
            DepartmentCatalog::adopt($aisle);
        }
        DepartmentCatalog::syncShop((int) CurrentFamily::id(), (string) $store);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['aisles' => $this->aisleListJson($store)]);
    }

    /** @return list<array{slug: string, name: string, archived: bool}> */
    private function customUnits(): array
    {
        return ShoppingUnit::orderBy('name')->orderBy('id')->get()
            ->map(fn (ShoppingUnit $u) => ['slug' => $u->slug, 'name' => $u->name, 'archived' => $u->archived_at !== null])
            ->values()->all();
    }

    public function storeUnit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'reuse' => ['sometimes', 'boolean'],
        ]);
        $unit = ShoppingUnit::place($data['name'], $request->boolean('reuse'));
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json([
            'id' => $unit->id,
            'slug' => $unit->slug,
            'name' => $unit->name,
            'archived' => $unit->archived_at !== null,
            'reused' => ! $unit->wasRecentlyCreated,
        ]);
    }

    public function updateUnit(Request $request, ShoppingUnit $unit): JsonResponse
    {
        abort_unless((int) $unit->family_id === (int) CurrentFamily::id(), 404);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'archived' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('name', $data)) {
            $unit->renameTo($data['name']);
        }
        if (array_key_exists('archived', $data)) {
            $unit->archived_at = $data['archived'] ? ($unit->archived_at ?? now()) : null;
            $unit->save();
        }
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json([
            'id' => $unit->id,
            'slug' => $unit->slug,
            'name' => $unit->name,
            'archived' => $unit->archived_at !== null,
        ]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'icon' => ['required', 'string', 'max:40'],
            'reuse' => ['sometimes', 'boolean'],
        ]);
        if (! in_array($data['icon'], DepartmentCatalog::ICONS, true)) {
            throw ValidationException::withMessages(['icon' => Translations::get('shopping.department_icon_invalid')]);
        }
        $dept = DepartmentCatalog::provision((int) CurrentFamily::id(), $data['name'], $data['icon'], $request->boolean('reuse'));
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json($this->departmentJson($dept));
    }

    public function updateDepartment(Request $request, ShoppingDepartment $department): JsonResponse
    {
        abort_unless((int) $department->family_id === (int) CurrentFamily::id(), 404);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'icon' => ['sometimes', 'string', 'max:40'],
            'archived' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('name', $data) && $data['name'] !== StoreTemplates::displayName($department->slug, $department->name)) {
            $department->renameTo($data['name']);
        }
        if (array_key_exists('icon', $data)) {
            $department->changeIcon($data['icon']);
        }
        if (array_key_exists('archived', $data)) {
            $data['archived'] ? $department->archive() : $department->restore();
        }
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json($this->departmentJson($department->fresh()));
    }

    public function destroyDepartment(Request $request, ShoppingDepartment $department): JsonResponse
    {
        $family = Family::findOrFail(CurrentFamily::id());
        abort_unless($request->user()->can('manageMembers', $family), 403);
        abort_unless((int) $department->family_id === (int) CurrentFamily::id(), 404);
        DepartmentCatalog::deleteUnusedCustom($department);
        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

        return response()->json(['ok' => true]);
    }

    public function reorderDepartments(Request $request): JsonResponse
    {
        $slugs = $request->validate(['slugs' => ['required', 'array'], 'slugs.*' => ['string']])['slugs'];
        DepartmentCatalog::reorder((int) CurrentFamily::id(), $slugs);

        return response()->json(['ok' => true]);
    }

    private function placeAisle(?string $store, string $name, string $icon, ?int $shopId = null): void
    {
        $dept = DepartmentCatalog::provision((int) CurrentFamily::id(), $name, $icon, true);
        $this->attachDepartment($store, $dept, $shopId);
    }

    private function attachDepartment(?string $store, ShoppingDepartment $dept, ?int $shopId = null): void
    {
        $familyId = (int) $dept->family_id;
        $store = (string) $store;
        $taken = ShoppingAisle::where('store', $store)
            ->where(fn ($q) => $q->where('slug', $dept->slug)->orWhere('catalog_slug', $dept->slug))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_on_shop')]);
        }
        $position = (int) $this->aisleRows($store)->max('position') + 1;
        $aisle = ShoppingAisle::create([
            'store' => $store,
            'slug' => $dept->slug,
            'name' => $dept->name,
            'icon' => $dept->icon,
            'position' => $position,
            'catalog_slug' => $dept->slug,
        ]);
        if ($shopId) {
            $aisle->shop_id = $shopId;
            $aisle->save();
        }
        DepartmentCatalog::rememberShop($familyId, $store, $dept->slug, $position);
    }

    private function departmentCount(): int
    {
        DepartmentCatalog::ensureBuiltins((int) CurrentFamily::id());

        return ShoppingDepartment::whereNull('archived_at')->count();
    }

    /** @return Collection<int, array{id: int, slug: string, name: string, label: string, icon: string, archived: bool, position: int}> */
    private function departmentPayload()
    {
        DepartmentCatalog::ensureBuiltins((int) CurrentFamily::id());

        return ShoppingDepartment::orderBy('position')->orderBy('id')->get()->map(fn (ShoppingDepartment $d) => $this->departmentJson($d))->values();
    }

    /** @return array{id: int, slug: string, name: string, label: string, icon: string, archived: bool, position: int, builtin: bool, canDelete: bool, blockers: list<array{key: string, count: int, message: string}>} */
    private function departmentJson(ShoppingDepartment $d): array
    {
        $state = DepartmentCatalog::deletionState($d);

        return [
            'id' => $d->id,
            'slug' => $d->slug,
            'name' => $d->name,
            'label' => StoreTemplates::displayName($d->slug, $d->name),
            'icon' => $d->icon,
            'archived' => $d->archived_at !== null,
            'position' => (int) $d->position,
            'builtin' => $state['builtin'],
            'canDelete' => $state['canDelete'],
            'blockers' => $state['blockers'],
        ];
    }

    /**
     * Quantity fields the create request actually sent. Validation may include omitted nullable keys
     * as null; those must stay omitted so create defaults can apply.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function quantityInput(Request $request, array $data): array
    {
        foreach (['quantity', 'quantity_mode', 'quantity_amount', 'quantity_unit'] as $key) {
            if (! $request->exists($key)) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /** @return list<array{slug: string, name: string, icon: string}> */
    private function departmentsNotOnShop(string $store): array
    {
        DepartmentCatalog::ensureBuiltins((int) CurrentFamily::id());
        $present = ShoppingAisle::where('store', $store)->get()
            ->flatMap(fn (ShoppingAisle $a) => [$a->slug, $a->catalog_slug])
            ->filter()
            ->all();

        return ShoppingDepartment::whereNull('archived_at')
            ->where('slug', '!=', DepartmentCatalog::FALLBACK)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->reject(fn (ShoppingDepartment $d) => in_array($d->slug, $present, true))
            ->map(fn (ShoppingDepartment $d) => ['slug' => $d->slug, 'name' => StoreTemplates::displayName($d->slug, $d->name), 'icon' => $d->icon])
            ->values()
            ->all();
    }
}
