<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class CalendarReminderDelivery extends Model
{
    use BelongsToFamily;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'calendar_event_reminder_deliveries';

    protected $fillable = [
        'family_id', 'event_id', 'reminder_id', 'shared_reminder_id', 'user_id', 'occurrence_key',
        'delivery_key', 'fire_at', 'status', 'sent_at',
    ];

    protected $casts = [
        'fire_at' => 'datetime',
        'sent_at' => 'datetime',
    ];
}
