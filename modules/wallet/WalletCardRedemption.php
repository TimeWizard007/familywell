<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletCardRedemption extends Model
{
    use BelongsToFamily;

    protected $table = 'wallet_card_redemptions';

    protected $fillable = [
        'family_id', 'wallet_card_id', 'user_id', 'action', 'amount', 'remaining_after',
        'idempotency_key', 'corrects_id', 'note',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(WalletCard::class, 'wallet_card_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
