<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryNotificationEpisode extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_notification_episodes';

    protected $fillable = [
        'family_id', 'product_id', 'condition', 'started_on', 'reminder_n', 'last_notified_on', 'closed_at',
    ];

    protected $casts = [
        'started_on' => 'date',
        'last_notified_on' => 'date',
        'closed_at' => 'datetime',
        'reminder_n' => 'integer',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(InventoryNotificationDelivery::class, 'episode_id');
    }

    public function identity(): string
    {
        return 'e'.$this->id.':r'.$this->reminder_n;
    }
}
