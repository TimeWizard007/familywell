<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Media\StoredImage;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WalletCard extends Model
{
    use BelongsToFamily;
    use SoftDeletes;

    public const TYPES = ['loyalty', 'membership', 'named', 'family', 'custom'];

    public const KINDS = ['card', 'coupon', 'voucher'];

    public const OFFER_TYPES = ['percent', 'fixed', 'promo'];

    public const USAGES = ['single', 'reusable'];

    public const STATUSES = ['active', 'redeemed', 'depleted'];

    public const COLORS = ['slate', 'green', 'blue', 'amber', 'rose', 'violet'];

    protected $table = 'wallet_cards';

    protected $fillable = [
        'family_id', 'owner_user_id', 'created_by', 'type', 'kind', 'offer_type', 'usage', 'status',
        'name', 'card_number', 'code_payload', 'redemption_code', 'last4', 'barcode_format',
        'photo_path', 'photo_back_path', 'cardholder_user_id', 'cardholder_name',
        'expires_on', 'remind_expiry', 'notes', 'provider_url', 'provider_name',
        'shopping_shop_id', 'shopping_shop_name',
        'discount_percent', 'discount_amount', 'initial_value', 'remaining_value', 'currency',
        'color', 'visibility',
    ];

    protected $hidden = ['card_number', 'code_payload', 'redemption_code', 'photo_path', 'photo_back_path'];

    protected $casts = [
        'card_number' => 'encrypted',
        'code_payload' => 'encrypted',
        'redemption_code' => 'encrypted',
        'expires_on' => 'date',
        'remind_expiry' => 'boolean',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function cardholder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cardholder_user_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(WalletCardMember::class, 'wallet_card_id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(WalletCardFavorite::class, 'wallet_card_id');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(WalletCardRedemption::class, 'wallet_card_id')->orderByDesc('id');
    }

    protected static function booted(): void
    {
        static::forceDeleting(function (self $card) {
            StoredImage::delete($card->photo_path);
            StoredImage::delete($card->photo_back_path);
            WalletCardRedemption::query()->where('wallet_card_id', $card->id)->delete();
            WalletCardReminder::query()->where('wallet_card_id', $card->id)->delete();
        });
    }

    public function isExpired(?string $today = null): bool
    {
        if (! $this->expires_on) {
            return false;
        }
        $today ??= FamilyClock::today((int) $this->family_id);

        return $this->expires_on->toDateString() < $today;
    }

    public function displayStatus(?string $today = null): string
    {
        if ($this->isExpired($today)) {
            return 'expired';
        }

        return $this->status ?: 'active';
    }

    public function isHistory(?string $today = null): bool
    {
        return in_array($this->displayStatus($today), ['redeemed', 'depleted', 'expired'], true);
    }

    public static function last4(?string $number): ?string
    {
        $digits = preg_replace('/\s+/', '', (string) $number) ?? '';
        if ($digits === '') {
            return null;
        }

        return mb_substr($digits, -4);
    }
}
