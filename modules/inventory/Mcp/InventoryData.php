<?php

namespace Modules\Inventory\Mcp;

use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\ExactQty;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryOff;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryScan;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;

// Shared lookups + payload shape for the Inventory MCP tools. Stock is family-wide (no per-item sharing:
// every member sees and edits the same items, like the web UI), so the BelongsToFamily scope under
// CurrentFamily IS the access rule — find() simply returns null for another family's item.
class InventoryData
{
    public static function item(mixed $id): ?InventoryItem
    {
        return InventoryItem::find((int) $id);
    }

    /** Compact item shape. category/location are KEYS (what the write tools accept back). */
    public static function payload(InventoryItem $i): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'state' => $i->state(), // expired | empty | expiring | low | unknown | good
            'quantity' => $i->authoritativeQuantity(), // decimal string; null = never measured
            'quantity_exact' => $i->authoritativeQuantity(),
            'unit' => $i->unit,
            'min_quantity' => ExactQty::fromDb($i->getRawOriginal('min_quantity') ?? $i->min_quantity) ?? '0',
            'target_quantity' => ExactQty::fromDb($i->getRawOriginal('target_quantity') ?? $i->target_quantity),
            'category' => $i->category,
            'location' => $i->location,
            'shop' => $i->shop,
            'expires_on' => $i->expires_at?->toDateString(),
            'auto_replenish' => $i->auto_replenish,
            'on_shopping_list' => $i->onShoppingList(),
            'url' => self::url("/m/inventory/items/{$i->id}"),
            'product_id' => $i->product_id,
            'product_public_id' => $i->product_id
                ? InventoryProduct::query()->where('id', $i->product_id)->value('public_id')
                : null,
            'tracking_mode' => $i->product_id
                ? InventoryTracking::mode(InventoryProduct::query()->find($i->product_id))
                : 'consumable',
        ];
    }

    public static function product(?string $publicId = null, mixed $itemId = null): ?InventoryProduct
    {
        if (is_string($publicId) && $publicId !== '') {
            return InventoryProduct::query()->where('public_id', $publicId)->first();
        }
        if ($itemId) {
            $item = InventoryItem::find((int) $itemId);

            return $item?->product_id ? InventoryProduct::query()->find($item->product_id) : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function productPayload(InventoryProduct $product): array
    {
        $product->loadMissing(['stockUnit', 'packages.purchaseUnit', 'barcodes']);
        $snapshot = InventoryStock::snapshot($product);

        return [
            'product_id' => $product->id,
            'public_id' => $product->public_id,
            'name' => $product->name,
            'brand' => $product->brand,
            'archived' => $product->archived_at !== null,
            'tracking_mode' => InventoryTracking::mode($product),
            'model' => $product->model,
            'unit' => $product->stockUnit?->key,
            'stock_state' => $product->stock_state,
            'on_hand' => $snapshot['onHand'],
            'usable' => $snapshot['usable'],
            'expired' => $snapshot['expired'],
            'packages' => $product->packages->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'stock_quantity' => ExactQty::fromDb($p->stock_quantity),
                'purchase_unit' => $p->purchaseUnit?->key,
            ])->values()->all(),
            'barcodes' => $product->barcodes->map(fn ($b) => [
                'code' => $b->code_raw,
                'format' => $b->format,
                'gtin14' => $b->gtin14,
            ])->values()->all(),
            'balances' => $snapshot['balances'],
            'url' => self::url('/m/inventory/products/'.$product->public_id),
        ];
    }

    /** @return array<string, mixed> */
    public static function lookup(string $code, ?string $format, bool $lookupOff): array
    {
        $resolved = InventoryScan::resolve($code, $format, true);
        $resolved['off'] = null;
        if ($lookupOff && ($resolved['kind'] ?? '') === 'unknown') {
            try {
                $resolved['off'] = InventoryOff::suggest($code, $format, false);
            } catch (ValidationException $e) {
                $resolved['off'] = [
                    'kind' => 'unavailable',
                    'reason' => InventoryOff::enabled() ? 'invalid' : 'disabled',
                    'message' => collect($e->errors())->flatten()->first(),
                ];
            }
        }

        return $resolved;
    }

    /**
     * The editable item fields, shared by inventory_add_item and inventory_update_item. Names match
     * InventoryItem::rules() except expires_on (-> expires_at), so tool input validates with the exact
     * rules the web form uses.
     */
    public static function fieldSchema($schema): array
    {
        return [
            'name' => $schema->string()->description('Item name, e.g. "Olive oil".'),
            'quantity' => $schema->string()->description('Exact stock quantity as a decimal string, in `unit`. Omit/null if unknown.'),
            'unit' => $schema->string()->description('Unit the quantity is counted in.')->enum(InventoryItem::UNITS),
            'min_quantity' => $schema->string()->description('At or below this the item is "low" (0 = no low alert). Exact decimal string.'),
            'target_quantity' => $schema->string()->description('The "full" level a purchase tops it up to. Exact decimal string.'),
            'category' => $schema->string()->description('Canonical category key or name. After the shared-taxonomy upgrade, household means Household Cleaning only when category_contract=canonical. Legacy Inventory household must be sent as supplies, or as household with category_contract=legacy. drinks and cleaning remain accepted aliases. A bare household on a migrated family is rejected.'),
            'category_contract' => $schema->string()->description('canonical or legacy. Required when category is the ambiguous key household on a migrated family. New clients should send canonical.'),
            'location' => $schema->string()->description('Location key or name; a new name creates the location.'),
            'shop' => $schema->string()->description('Where it is usually bought (shop name).'),
            'expires_on' => $schema->string()->format('date')->description('YYYY-MM-DD.'),
            'auto_replenish' => $schema->boolean()->description('Include in "add all low items to Shopping" (default true).'),
            'notes' => $schema->string()->description('Free-text notes.'),
        ];
    }

    /** Tool arguments -> InventoryItem::rules() field names (only the ones actually sent). */
    public static function fieldsFrom(array $args): array
    {
        if (array_key_exists('expires_on', $args)) {
            $args['expires_at'] = $args['expires_on'];
        }

        return array_intersect_key($args, InventoryItem::rules());
    }

    public static function shoppingEnabled(): bool
    {
        return app(ModuleRegistry::class)->isEnabled('shopping', (int) CurrentFamily::id());
    }

    public static function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
