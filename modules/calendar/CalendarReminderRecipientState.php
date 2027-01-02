<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class CalendarReminderRecipientState extends Model
{
    use BelongsToFamily;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'calendar_event_reminder_recipient_states';

    protected $fillable = [
        'family_id', 'delivery_id', 'user_id', 'status', 'sent_at',
        'in_app_status', 'in_app_notification_id', 'push_status', 'push_attempts',
        'next_retry_at', 'last_push_error', 'email_status', 'email_attempts', 'last_email_error',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'push_attempts' => 'integer',
        'email_attempts' => 'integer',
        'next_retry_at' => 'datetime',
    ];
}
