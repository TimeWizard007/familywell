<?php

namespace Modules\Inventory;

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Validation\ValidationException;

/**
 * Server-side scan resolution. Scanning never writes stock, shopping, or catalog rows.
 * Open Food Facts is never contacted during resolve. Explicit lookup is InventoryOff.
 */
final class InventoryScan
{
    public const MAX_INPUT = 512;

    /**
     * @return array<string, mixed>
     */
    public static function resolve(string $raw, ?string $format = null, bool $includeStock = true): array
    {
        $value = trim($raw);
        if ($value === '' || strlen($value) > self::MAX_INPUT) {
            throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_invalid')]);
        }

        if (InventoryQr::looksLikeUrl($value)) {
            return self::resolveQr($value, $includeStock);
        }

        return self::resolveBarcode($value, $format, $includeStock);
    }

    /**
     * Resolve never contacts Open Food Facts. Callers that want a suggestion use InventoryOff::suggest.
     *
     * @return array<string, mixed>|null
     */
    public static function offSuggestion(string $gtin14): ?array
    {
        unset($gtin14);

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveQr(string $value, bool $includeStock): array
    {
        $parsed = InventoryQr::parse($value);
        if ($parsed === null) {
            throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_external_qr')]);
        }

        if ($parsed['kind'] === 'product') {
            $product = InventoryProduct::withTrashed()->where('public_id', $parsed['publicId'])->first();
            if (! $product || (int) $product->family_id !== (int) CurrentFamily::id()) {
                throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_unknown_qr')]);
            }
            if ($product->trashed()) {
                return [
                    'kind' => 'missing',
                    'target' => 'product',
                    'message' => Translations::get('inventory.scan_deleted_product'),
                ];
            }

            return self::productPayload($product, null, $includeStock, 'qr');
        }

        if ($parsed['kind'] === 'warehouse') {
            $warehouse = InventoryWarehouse::query()->where('public_id', $parsed['publicId'])->first();
            if (! $warehouse || (int) $warehouse->family_id !== (int) CurrentFamily::id()) {
                throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_unknown_qr')]);
            }

            return self::warehousePayload($warehouse, $includeStock);
        }

        if ($parsed['kind'] === 'asset') {
            $asset = InventoryAsset::query()->with(['product', 'location'])->where('public_id', $parsed['publicId'])->first();
            if (! $asset || (int) $asset->family_id !== (int) CurrentFamily::id()) {
                throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_unknown_qr')]);
            }

            $payload = InventoryAssetCare::schemaReady()
                ? InventoryAssetCare::payload($asset, null, false)
                : InventoryAssets::payload($asset);
            foreach (['purchaseAmount', 'purchaseAmountMajor', 'purchaseCurrency', 'saleAmount', 'saleAmountMajor', 'saleCurrency', 'saleRecipient', 'purchaseNotes', 'invoiceNumber', 'documents', 'photos', 'spends', 'conversion'] as $private) {
                unset($payload[$private]);
            }

            return [
                'kind' => 'asset',
                'asset' => $payload,
                'url' => '/m/inventory/assets/'.$asset->public_id,
                'qrUrl' => InventoryQr::assetUrl($asset->public_id),
                'historical' => ! $asset->possessed(),
                'canTransfer' => $asset->possessed(),
                'locationPublicId' => $asset->location?->public_id,
                'locationHref' => $asset->location?->public_id ? '/m/inventory/l/'.$asset->location->public_id : null,
            ];
        }

        $location = InventoryLocation::query()->where('public_id', $parsed['publicId'])->first();
        if (! $location || (int) $location->family_id !== (int) CurrentFamily::id()) {
            throw ValidationException::withMessages(['code' => Translations::get('inventory.scan_unknown_qr')]);
        }

        return self::locationPayload($location, $includeStock);
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveBarcode(string $value, ?string $format, bool $includeStock): array
    {
        try {
            $normalized = Barcode::normalize($value, $format);
        } catch (\InvalidArgumentException $e) {
            $key = str_contains($e->getMessage(), 'explicit') ? 'inventory.barcode_format_required' : 'inventory.barcode_invalid';
            throw ValidationException::withMessages(['code' => Translations::get($key)]);
        }

        $barcode = InventoryProductBarcode::query()->where('gtin14', $normalized['gtin14'])->first();
        if (! $barcode) {
            return [
                'kind' => 'unknown',
                'format' => $normalized['format'],
                'code' => $normalized['display'],
                'gtin14' => $normalized['gtin14'],
                'off' => self::offSuggestion($normalized['gtin14']),
            ];
        }

        $product = InventoryProduct::withTrashed()->where('id', $barcode->product_id)->first();
        if (! $product || $product->trashed()) {
            return [
                'kind' => 'missing',
                'target' => 'product',
                'message' => Translations::get('inventory.scan_deleted_product'),
            ];
        }

        $package = $barcode->package_id
            ? InventoryProductPackage::query()->where('id', $barcode->package_id)->where('product_id', $product->id)->first()
            : null;

        return self::productPayload($product, $package, $includeStock, 'barcode', $normalized);
    }

    /**
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}|null  $normalized
     * @return array<string, mixed>
     */
    public static function productPayload(InventoryProduct $product, ?InventoryProductPackage $package, bool $includeStock, string $via, ?array $normalized = null): array
    {
        $product->loadMissing(['stockUnit', 'packages.purchaseUnit', 'defaultLocation', 'legacyItem']);
        $payload = [
            'kind' => 'product',
            'via' => $via,
            'format' => $normalized['format'] ?? null,
            'code' => $normalized['display'] ?? null,
            'gtin14' => $normalized['gtin14'] ?? null,
            'product' => [
                'id' => $product->id,
                'publicId' => $product->public_id,
                'name' => $product->name,
                'brand' => $product->brand,
                'photoUrl' => $product->photoUrl(true),
                'archived' => $product->archived_at !== null,
                'unit' => $product->stockUnit?->key,
                'href' => '/m/inventory/products/'.$product->public_id,
                'qrUrl' => InventoryQr::productUrl($product->public_id),
                'legacyItemId' => $product->legacy_item_id,
                'trackingMode' => InventoryTracking::mode($product),
            ],
            'package' => $package ? [
                'id' => $package->id,
                'name' => $package->name,
                'stockQuantity' => ExactQty::fromDb($package->stock_quantity),
                'purchaseUnit' => $package->purchaseUnit?->key,
            ] : null,
        ];

        if (! $includeStock) {
            return $payload;
        }

        $snapshot = InventoryStock::snapshot($product);
        $payload['stock'] = $snapshot;
        $payload['locations'] = InventoryLocation::forFamily()
            ->map(fn (InventoryLocation $location) => [...$location->toPayload(), 'id' => $location->id])
            ->values()
            ->all();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public static function locationPayload(InventoryLocation $location, bool $includeStock): array
    {
        $parent = $location->parent_id ? InventoryLocation::query()->find($location->parent_id) : null;
        $crumb = InventoryWarehouse::schemaReady() ? InventoryWarehouseCatalog::breadcrumb($location) : ['warehouse' => null, 'locations' => []];
        $payload = [
            'kind' => 'location',
            'location' => [
                ...$location->toPayload(),
                'id' => $location->id,
                'parentName' => $parent?->name,
                'href' => '/m/inventory/l/'.$location->public_id,
                'qrUrl' => InventoryQr::locationUrl((string) $location->public_id),
                'archived' => $location->archived_at !== null,
                'breadcrumb' => $crumb,
                'warehouse' => $crumb['warehouse'],
            ],
        ];
        if (! $includeStock) {
            return $payload;
        }

        $limit = InventoryPage::MAX;
        $balances = InventoryBalance::query()
            ->with(['product.stockUnit', 'batch'])
            ->where('location_id', $location->id)
            ->whereHas('product')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();
        $payload['stockHasMore'] = $balances->count() > $limit;
        $payload['stock'] = $balances->take($limit)
            ->map(function (InventoryBalance $balance) {
                $expires = optional($balance->batch?->expires_on)->toDateString();

                return [
                    'product' => $balance->product?->name,
                    'publicId' => $balance->product?->public_id,
                    'quantity' => ExactQty::fromDb($balance->quantity) ?? '0',
                    'unit' => $balance->product?->stockUnit?->key,
                    'expiresOn' => $expires,
                    'lotCode' => $balance->batch?->lot_code,
                    'batchKind' => $balance->batch?->kind,
                ];
            })
            ->values()
            ->all();
        $descendantIds = collect(InventoryLocationTree::subtree($location))->pluck('id')->all();
        $descendants = InventoryBalance::query()
            ->with(['product.stockUnit', 'batch'])
            ->whereIn('location_id', $descendantIds)
            ->whereHas('product')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();
        $payload['descendantHasMore'] = $descendants->count() > $limit;
        $payload['descendantStock'] = $descendants->take($limit)
            ->map(fn (InventoryBalance $balance) => [
                'product' => $balance->product?->name,
                'publicId' => $balance->product?->public_id,
                'quantity' => ExactQty::fromDb($balance->quantity) ?? '0',
                'unit' => $balance->product?->stockUnit?->key,
                'locationId' => $balance->location_id,
                'expiresOn' => optional($balance->batch?->expires_on)->toDateString(),
            ])
            ->values()
            ->all();

        return $payload;
    }

    /** @return array<string, mixed> */
    public static function warehousePayload(InventoryWarehouse $warehouse, bool $includeStock): array
    {
        $limit = InventoryPage::MAX;
        $locationRows = InventoryLocation::query()->where('warehouse_id', $warehouse->id)->whereNull('archived_at')->orderBy('position')->orderBy('id')->limit($limit + 1)->get();
        $locationsHasMore = $locationRows->count() > $limit;
        $locations = $locationRows->take($limit)
            ->map(fn (InventoryLocation $location) => [
                ...$location->toPayload(),
                'id' => $location->id,
                'breadcrumb' => InventoryWarehouseCatalog::breadcrumb($location),
            ])->values()->all();
        $payload = [
            'kind' => 'warehouse',
            'requiresLocation' => true,
            'warehouse' => $warehouse->toPayload(),
            'locations' => $locations,
            'locationsHasMore' => $locationsHasMore,
        ];
        if (! $includeStock) {
            return $payload;
        }
        $ids = InventoryLocation::query()->where('warehouse_id', $warehouse->id)->whereNull('archived_at')->pluck('id');
        $stockRows = $ids->isEmpty() ? collect() : InventoryBalance::query()
            ->with(['product.stockUnit', 'batch', 'location'])
            ->whereIn('location_id', $ids)
            ->whereHas('product')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();
        $payload['stockHasMore'] = $stockRows->count() > $limit;
        $payload['stock'] = $stockRows->take($limit)
            ->map(fn (InventoryBalance $balance) => [
                'product' => $balance->product?->name,
                'publicId' => $balance->product?->public_id,
                'quantity' => ExactQty::fromDb($balance->quantity) ?? '0',
                'unit' => $balance->product?->stockUnit?->key,
                'locationId' => $balance->location_id,
                'location' => $balance->location?->name,
                'expiresOn' => optional($balance->batch?->expires_on)->toDateString(),
            ])->values()->all();

        return $payload;
    }
}
