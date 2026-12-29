<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\Rule;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingShop;

/**
 * A thing the family keeps, consumes and replenishes. Its STATE (good/low/empty/expiring/expired/
 * unknown) is never stored — it is derived here from quantity, min_quantity and expires_at, so it is
 * always consistent with the numbers and there is one source of truth for the UI, filters and tests.
 */
class InventoryItem extends Model
{
    use BelongsToFamily;

    // 30-day trash (InventoryTrash, trash:purge). Its log + alert rows stay while trashed and cascade at
    // purge. Its Replenish shopping row stays on the list; buying it tops nothing up meanwhile (the
    // shopping.item.bought hook looks items up through this model, which hides trashed rows).
    use SoftDeletes;

    protected $table = 'inventory_items';

    protected $fillable = [
        'name', 'quantity', 'unit', 'category', 'location', 'shop', 'min_quantity',
        'target_quantity', 'expires_at', 'auto_replenish', 'shopping_item_id',         'notes', 'created_by', 'family_id', 'product_id', 'quantity_exact',
    ];

    protected $casts = [
        'quantity' => 'string',
        'quantity_exact' => 'string',
        'min_quantity' => 'string',
        'target_quantity' => 'string',
        'expires_at' => 'date',
        'auto_replenish' => 'boolean',
    ];

    public function save(array $options = [])
    {
        if ($this->isDirty('category') || ! $this->exists) {
            return DepartmentCatalog::guardReference($this->category, fn () => parent::save($options));
        }

        return parent::save($options);
    }

    protected static function booted(): void
    {
        // Categories/locations are referenced by key and can only be deleted while no LIVE item uses them,
        // so a trashed item may come back pointing at one that's gone: clear it rather than orphan it.
        static::restoring(function (self $item) {
            if ($item->category) {
                $contract = SharedProductCategories::migrationCompleted((int) $item->family_id) ? 'canonical' : null;
                $canonical = SharedProductCategories::canonicalKey((int) $item->family_id, $item->category, 'inventory', $contract);
                if ($canonical) {
                    $item->category = $canonical;
                } elseif (! in_array($item->category, InventoryCategory::keysFor($item->family_id), true)) {
                    $item->category = null;
                }
            }
            if ($item->location && ! in_array($item->location, InventoryLocation::keysFor($item->family_id), true)) {
                $item->location = null;
            }
        });

        // Catalog metadata follows the live item. After P2, quantity is projected from the ledger.
        static::saved(function (self $item) {
            if (InventoryProjection::$writing || InventoryCatalog::$syncing) {
                return;
            }
            InventoryCatalog::syncFromItem($item);
            InventoryCutover::ensureOpened($item);
        });
        static::deleted(function (self $item) {
            if ($item->isForceDeleting()) {
                // Keep the product, batches, balances and ledger. Only the compatibility row goes away.
                InventoryProduct::withTrashed()->where('legacy_item_id', $item->id)->update(['legacy_item_id' => null]);

                return;
            }
            InventoryCatalog::syncTrash($item, true);
        });
        static::restored(fn (self $item) => InventoryCatalog::syncTrash($item, false));
    }

    // The units a quantity can be measured in. Kept here (not a DB enum) so adding a unit is a code
    // change, and validation reads from one list.
    public const UNITS = ['pieces', 'g', 'kg', 'ml', 'L', 'packs', 'bottles', 'boxes'];

    // An item counts as "expiring" when it expires within this many days (inclusive). One knob, so the
    // overview card, the All Items filter and the item detail all agree on "expiring soon".
    public const EXPIRING_WITHIN_DAYS = 7;

    // An otherwise-fine item counts as "stale" when nothing has touched it in this long — a soft nudge
    // ("have we run out and forgotten to log it?"), surfaced only on the Needs Attention screen. It is
    // deliberately NOT one of the derived STATES: staleness is orthogonal to stock level (a good/unknown
    // item that's simply gone quiet), so folding it into state() would muddy the one-state-per-item rule.
    public const STALE_AFTER_DAYS = 45;

    // The derived states, most-urgent first. `state()` returns exactly one; this order IS the tie-break
    // when several conditions hold at once (see state()).
    public const STATES = ['expired', 'empty', 'expiring', 'low', 'unknown', 'good'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(InventoryLog::class)->latest();
    }

    /**
     * The OPEN shopping item this stock has been surfaced onto, or null. Set when the item is added to
     * Shopping (P4 loop) and cleared once that shopping item is bought — so a non-null link always means
     * "there is a live, not-yet-bought shopping row for this item". nullOnDelete on the FK keeps it honest
     * if the shopping item is removed straight from the Shopping UI.
     */
    public function shoppingItem(): BelongsTo
    {
        return $this->belongsTo(ShoppingItem::class, 'shopping_item_id');
    }

    /**
     * The single derived state for this item. Precedence (most urgent wins), so an item that is both
     * expired and empty reads as "expired":
     *   expired  — has an expiry date in the past
     *   empty    — a known quantity of exactly 0
     *   expiring — expires within EXPIRING_WITHIN_DAYS days
     *   low      — a known quantity at/below min_quantity (min_quantity 0 disables this threshold)
     *   unknown  — no measured quantity (quantity is NULL) — a first-class, non-error state
     *   good     — has stock, above min, not near expiry
     *
     * Rationale for unknown below the actionable states: expiry/emptiness/low are things to act on;
     * "unknown" only means "we haven't measured", so a known-actionable signal (e.g. expiring) should
     * still surface over it.
     */
    public function state(): string
    {
        $qty = $this->authoritativeQuantity();
        $today = FamilyClock::today($this->family_id);
        $expires = optional($this->expires_at)->toDateString();

        if ($expires !== null && $expires < $today) {
            return 'expired';
        }

        if ($qty !== null && ExactQty::compare($qty, '0') <= 0) {
            return 'empty';
        }

        if ($expires !== null && $expires <= FamilyClock::date($this->family_id)->addDays(self::EXPIRING_WITHIN_DAYS)->toDateString()) {
            return 'expiring';
        }

        $min = ExactQty::fromDb($this->getRawOriginal('min_quantity') ?? $this->min_quantity) ?? '0';
        if ($qty !== null && ExactQty::compare($min, '0') === 1 && ExactQty::compare($qty, $min) <= 0) {
            return 'low';
        }

        if ($qty === null) {
            return 'unknown';
        }

        return 'good';
    }

    public function authoritativeQuantity(): ?string
    {
        if (InventoryProjection::ready()) {
            $product = $this->product_id
                ? InventoryProduct::withTrashed()->find($this->product_id)
                : InventoryProduct::withTrashed()->where('legacy_item_id', $this->id)->first();
            if ($product) {
                return InventoryStock::onHand($product);
            }
        }
        $exact = $this->getRawOriginal('quantity_exact');
        if ($exact !== null && $exact !== '') {
            return ExactQty::fromDb($exact);
        }

        return ExactQty::fromDb($this->getRawOriginal('quantity'));
    }

    // The states that mean "act on this now" — the stock is short or the item is going/gone off. Kept as
    // one list so every screen (overview counts, Needs Attention buckets, category/location attention
    // tallies) agrees on what "needs attention" means.
    public const ATTENTION_STATES = ['expired', 'empty', 'expiring', 'low'];

    /** True when this item wants replenishing (drives the "Needs attention" list + the P4 Shopping loop). */
    public function needsAttention(): bool
    {
        return in_array($this->state(), self::ATTENTION_STATES, true);
    }

    // The states that mean "we are short on stock and should buy more" — the ones the Shopping loop acts
    // on. Deliberately NOT expiring/expired: an item can be going off while still fully stocked, and
    // "throw it out" is not "buy another", so expiry is a Needs-Attention signal but not a replenishment
    // one. Buying more is driven purely by how much is left (low = at/below min, empty = none).
    public const REPLENISH_STATES = ['low', 'empty'];

    /** True when the stock is short enough to want buying more (low or empty). Drives the replenishment screen. */
    public function wantsReplenishment(): bool
    {
        return in_array($this->state(), self::REPLENISH_STATES, true);
    }

    /**
     * True when this item is already surfaced on a live shopping list. The link column is cleared the
     * moment its shopping item is bought, so a non-null value reliably means "an open shopping row still
     * exists" — the single fact the loop uses to stay idempotent (never add the same item twice while one
     * is still open).
     */
    public function onShoppingList(): bool
    {
        return $this->shopping_item_id !== null;
    }

    /**
     * The quantity this item should be topped up to when a purchase lands (Shopping -> Inventory). Prefer
     * the explicit target ("full"); else fall back to twice the minimum, matching barFraction()'s notion
     * of "full = 2x min" so the bar reads full after a buy; else, with neither set, 1 — just enough to
     * lift an empty/low item out of that state. Always returns a positive number, so a purchase always
     * records a concrete replenished amount and the item leaves the low/empty state.
     */
    public function replenishTarget(): string
    {
        return InventoryStock::replenishTarget($this);
    }

    /**
     * True when this item is fine on stock (good or unknown) but has gone untouched for STALE_AFTER_DAYS.
     * Only non-attention items can be stale — anything already low/empty/expiring surfaces under its own,
     * more urgent, state instead, so the Needs Attention buckets never double-count an item. `updated_at`
     * is the last time anything about the item changed (a quantity move touches it), so it stands in for
     * "last checked" without needing to read the log.
     */
    public function isStale(): bool
    {
        if ($this->needsAttention()) {
            return false;
        }

        return $this->updated_at !== null && $this->updated_at->lt(now()->subDays(self::STALE_AFTER_DAYS));
    }

    /**
     * The fraction (0..1) a quantity bar should fill, or null when there's nothing to measure against.
     * Denominator is the target ("full") level if set, else twice the min (so "at min" reads as
     * half-full). Unknown quantity has no bar.
     */
    public function barFraction(): ?float
    {
        $qty = $this->authoritativeQuantity();
        if ($qty === null) {
            return null;
        }
        $target = ExactQty::fromDb($this->getRawOriginal('target_quantity') ?? $this->target_quantity);
        $min = ExactQty::fromDb($this->getRawOriginal('min_quantity') ?? $this->min_quantity) ?? '0';
        $denominator = ($target !== null && ExactQty::compare($target, '0') === 1)
            ? $target
            : (ExactQty::compare($min, '0') === 1 ? ExactQty::add($min, $min) : null);
        if ($denominator === null) {
            return null;
        }
        // Display-only ratio for the bar width. Not used as stock arithmetic.
        $ratio = (float) bcdiv(ExactQty::normalize($qty), ExactQty::normalize($denominator), 6);

        return max(0.0, min(1.0, $ratio));
    }

    /**
     * The wire shape every screen renders an item from. camelCase for the client; `state`/`bar` are the
     * derived values so the frontend never re-implements the logic.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'quantity' => $this->payloadQuantity(),
            'quantityExact' => $this->authoritativeQuantity(),
            'unit' => $this->unit,
            'category' => $this->category,         // category key
            'location' => $this->location,         // location key
            'shop' => $this->shop,                 // shop NAME (matches shopping_items.store), or null
            'minQuantity' => ExactQty::fromDb($this->getRawOriginal('min_quantity') ?? $this->min_quantity) ?? '0',
            'targetQuantity' => ExactQty::fromDb($this->getRawOriginal('target_quantity') ?? $this->target_quantity),
            'productPublicId' => $this->product_id ? InventoryProduct::withTrashed()->where('id', $this->product_id)->value('public_id') : null,
            'expiresAt' => optional($this->expires_at)->toDateString(),
            'autoReplenish' => $this->auto_replenish,
            'notes' => $this->notes,
            // Shopping-loop link. `onShoppingList` (from the column) tells every screen whether to show
            // "Shopping · Added" instead of an Add button; `shoppingListId` is filled only when the
            // relation is eager-loaded, so the badge can deep-link to the list (null => badge without a link).
            'onShoppingList' => $this->onShoppingList(),
            'shoppingListId' => $this->relationLoaded('shoppingItem') ? optional($this->shoppingItem)->shopping_list_id : null,
            'state' => $this->state(),
            'stale' => $this->isStale(),   // soft "gone quiet" flag, orthogonal to state (Needs Attention)
            'bar' => $this->barFraction(),
            'createdBy' => $this->created_by,
            'updatedAt' => optional($this->updated_at)->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------------------------------------------
    // Writes. Moved here from InventoryController so the web forms and the MCP tools apply the exact same
    // validation, category/location/shop resolution and history logging (same pattern as
    // TaskList::addTask / Vehicle::logFuel). The controller is a thin caller of these.
    // ---------------------------------------------------------------------------------------------------

    /**
     * Validation for Add/Edit. `category`/`location` come in as a free string that is either an existing
     * key (picked) or a new display name (typed) — resolved to a key by InventoryCategory/Location::resolve.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'min:0'],           // null => "unknown"
            'unit' => ['required', Rule::in(self::UNITS)],
            'category' => ['nullable', 'string', 'max:60'],
            'category_contract' => ['nullable', 'string', Rule::in(['canonical', 'legacy'])],
            'location' => ['nullable', 'string', 'max:60'],
            'shop' => ['nullable', 'string', 'max:255'],             // a shop NAME, as Shopping stores it
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            'target_quantity' => ['nullable', 'numeric', 'min:0'],
            'expires_at' => ['nullable', 'date'],
            'auto_replenish' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** Add Item: create from validated rules() data and log its opening stock. */
    public static function createFrom(array $data, int $userId): self
    {
        $item = static::create([...self::attributesFrom($data), 'created_by' => $userId]);
        InventoryStock::initializeCreated($item, $userId);
        $item->refresh();

        // Every item starts its history with an "added" row carrying its opening quantity (null delta
        // when the amount is unknown), so the overview feed and item history show the creation.
        $opening = $item->authoritativeQuantity();
        $item->logChange($opening, 'added', $userId);

        return $item;
    }

    /** Edit Item: replace every field from validated rules() data. A changed quantity is logged as an adjustment. */
    public function applyEdit(array $data, int $userId): void
    {
        $before = $this->authoritativeQuantity();
        $attrs = self::attributesFrom($data);
        $wanted = $attrs['quantity'];
        unset($attrs['quantity']);
        $this->update($attrs);

        if ($wanted !== null) {
            $after = ExactQty::fromInput($wanted);
            if ($before === null || ExactQty::compare($before, $after) !== 0) {
                InventoryStock::setAbsolute($this, $after, $userId);
                $delta = ($before !== null) ? ExactQty::sub($after, $before) : null;
                $this->logChange($delta, 'adjusted', $userId);
            }
        }
        $this->refresh();
    }

    /**
     * Quick Quantity Update: set the new absolute quantity and record the movement — consumed vs added by
     * its sign, so history stays consistent with the stored amount. A no-op (same amount) writes nothing.
     */
    public function setQuantity(mixed $after, int $userId): void
    {
        $before = $this->authoritativeQuantity();
        InventoryStock::setAbsolute($this, $after, $userId, 'reconcile');
        $this->refresh();
        $now = $this->authoritativeQuantity() ?? '0';
        $base = $before ?? '0';
        if (ExactQty::compare($now, $base) !== 0) {
            $delta = ExactQty::sub($now, $base);
            $this->logChange($delta, ExactQty::isNegative($delta) ? 'consumed' : 'added', $userId);
        }
    }

    /** Write one history row. family_id is filled by BelongsToFamily on create. */
    public function logChange(mixed $delta, string $type, ?int $userId): void
    {
        InventoryLog::create([
            'inventory_item_id' => $this->id,
            'delta' => $delta,
            'type' => $type,
            'user_id' => $userId,
        ]);
    }

    public function payloadQuantity(): string|int|null
    {
        $exact = $this->authoritativeQuantity();
        if ($exact === null) {
            return null;
        }
        if (ExactQty::fitsLegacyProjection($exact) && ! str_contains($exact, '.')) {
            return (int) $exact;
        }

        return $exact;
    }

    /** Column values for create/edit, with category/location/shop resolved (minting custom ones as typed). */
    private static function attributesFrom(array $data): array
    {
        return [
            'name' => $data['name'],
            'quantity' => array_key_exists('quantity', $data) && $data['quantity'] !== null && $data['quantity'] !== ''
                ? ExactQty::fromInput($data['quantity'])
                : null,                // null => the "unknown" state
            'unit' => $data['unit'],
            'category' => InventoryCategory::resolve($data['category'] ?? null, $data['category_contract'] ?? null),
            'location' => InventoryLocation::resolve($data['location'] ?? null),
            // A trimmed shop NAME (Shopping links items to shops by name). ensure() keeps a ShoppingShop row
            // for it, exactly as Shopping does when a store is typed, so it already shows in the Shops view.
            'shop' => ShoppingShop::ensure($data['shop'] ?? null)?->name,
            'min_quantity' => isset($data['min_quantity']) && $data['min_quantity'] !== '' && $data['min_quantity'] !== null
                ? ExactQty::fromInput($data['min_quantity'])
                : 0,
            'target_quantity' => isset($data['target_quantity']) && $data['target_quantity'] !== '' && $data['target_quantity'] !== null
                ? ExactQty::fromInput($data['target_quantity'])
                : null,
            'expires_at' => $data['expires_at'] ?? null,
            'auto_replenish' => $data['auto_replenish'] ?? true,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * The Needs Attention buckets: Empty, Running Low, Expiring Soon (expiring + already-expired), and
     * Stale (fine on stock but gone quiet). An item lands in exactly one bucket (its most urgent signal),
     * so a total is a straight sum. Expiring is soonest first (no date last); stale is quietest first.
     * Shared by the Needs Attention screen and the MCP tool.
     *
     * @param  iterable<InventoryItem>  $items
     * @return array{empty: list<InventoryItem>, low: list<InventoryItem>, expiring: list<InventoryItem>, stale: list<InventoryItem>}
     */
    public static function attentionBuckets(iterable $items): array
    {
        $b = ['empty' => [], 'low' => [], 'expiring' => [], 'stale' => []];
        foreach ($items as $i) {
            $state = $i->state();
            if ($state === 'empty' || $state === 'low') {
                $b[$state][] = $i;
            } elseif ($state === 'expiring' || $state === 'expired') {
                $b['expiring'][] = $i;
            } elseif ($i->isStale()) {
                $b['stale'][] = $i;
            }
        }
        usort($b['expiring'], fn (self $a, self $c) => ($a->expires_at?->getTimestamp() ?? PHP_INT_MAX) <=> ($c->expires_at?->getTimestamp() ?? PHP_INT_MAX));
        usort($b['stale'], fn (self $a, self $c) => ($a->updated_at?->getTimestamp() ?? 0) <=> ($c->updated_at?->getTimestamp() ?? 0));

        return $b;
    }
}
