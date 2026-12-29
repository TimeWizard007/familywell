<?php

namespace Modules\Wallet;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletCardReminder extends Model
{
    use BelongsToFamily;

    protected $table = 'wallet_card_reminders';

    protected $fillable = [
        'family_id', 'wallet_card_id', 'user_id', 'days_before', 'expires_on', 'sent_at',
        'in_app_status', 'in_app_notification_id', 'push_status', 'push_attempts',
        'next_retry_at', 'last_push_error',
    ];

    protected $casts = [
        'expires_on' => 'date',
        'sent_at' => 'datetime',
        'next_retry_at' => 'datetime',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(WalletCard::class, 'wallet_card_id');
    }
}
