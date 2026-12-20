<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryNotificationDelivery extends Model
{
    use BelongsToFamily;

    public const STATUS_CLAIMED = 'claimed';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $table = 'inventory_notification_deliveries';

    protected $fillable = [
        'family_id', 'product_id', 'recipient_id', 'episode_id', 'condition', 'identity',
        'status', 'claim_token', 'attempts', 'claimed_at', 'sent_at', 'last_error',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
