<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetNotificationDelivery extends Model
{
    use BelongsToFamily;

    public const STATUS_CLAIMED = 'claimed';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SUPPRESSED = 'suppressed';

    protected $table = 'inventory_asset_notification_deliveries';

    protected $fillable = [
        'family_id', 'asset_id', 'reminder_id', 'recipient_id', 'kind', 'identity',
        'status', 'claim_token', 'attempts', 'claimed_at', 'sent_at', 'last_error',
        'in_app_status', 'in_app_notification_id', 'push_status', 'push_attempts', 'next_retry_at', 'last_push_error',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
        'push_attempts' => 'integer',
        'next_retry_at' => 'datetime',
    ];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
