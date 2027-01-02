<?php

namespace Modules\Shopping;

use App\Models\Family;
use App\Support\Media\StoredImage;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A shop the family buys from. Owns the aisle layout and powers the "Shops" view (everything you need
// at that shop across every list you can see). Items/lists reference a shop by its `name`; renaming a
// shop cascades that name across items/lists/aisles so the links stay intact.
class ShoppingShop extends Model
{
    use BelongsToFamily;

    protected $table = 'shopping_shops';

    protected $fillable = ['name', 'icon', 'color', 'position', 'template'];

    // Every way a shop gets or changes its name (web, MCP, a list's store) saves through here: match it to a known
    // brand for its logo (ShopBrands), preferring brands sold in the family's country. A custom logo_path is left alone.
    protected static function booted(): void
    {
        static::saving(function (ShoppingShop $shop) {
            if ($shop->isDirty('name')) {
                $tz = Family::whereKey($shop->family_id ?? CurrentFamily::id())->value('timezone');
                $shop->brand = ShopBrands::match($shop->name, ShopBrands::countryOf($tz));
            }
        });
        static::deleting(function (ShoppingShop $shop) {
            StoredImage::delete($shop->logo_path);
        });
    }

    /** Custom family logo, else the matched brand's, else null for a letter tile. */
    public function logoUrl(): ?string
    {
        if ($this->logo_path) {
            return StoredImage::url('shopping.shops.logo', $this->id, $this->logo_path, thumb: true);
        }

        return ShopBrands::logo($this->brand);
    }

    public function automaticLogoUrl(): ?string
    {
        return ShopBrands::logo($this->brand);
    }

    public function hasCustomLogo(): bool
    {
        return filled($this->logo_path);
    }

    public function aisles(): HasMany
    {
        return $this->hasMany(ShoppingAisle::class, 'shop_id')->orderBy('position')->orderBy('id');
    }

    // Make sure a shop row exists for a store name (called whenever a store is typed on an item/list),
    // so the Shops list stays complete. No-op for an empty name. Family scoping via BelongsToFamily.
    public static function ensure(?string $name): ?self
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return static::firstOrCreate(['name' => $name]);
    }

    /**
     * Exact shop-name => logo URL for authorized reuse. Empty when Shopping tables are absent.
     *
     * @return array<string, string|null>
     */
    public static function logosByName(): array
    {
        return static::query()->orderBy('name')->get()
            ->mapWithKeys(fn (self $shop) => [$shop->name => $shop->logoUrl()])
            ->all();
    }
}
