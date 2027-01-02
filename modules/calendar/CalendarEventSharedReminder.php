<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarEventSharedReminder extends Model
{
    use BelongsToFamily;

    public const MODE_ME = 'me';

    public const MODE_FAMILY = 'family';

    public const MODE_SELECTED = 'selected';

    protected $table = 'calendar_event_shared_reminders';

    protected $fillable = [
        'family_id', 'event_id', 'created_by', 'offset_minutes', 'recipient_mode',
        'channel_in_app', 'channel_push', 'channel_email',
    ];

    protected $casts = [
        'offset_minutes' => 'integer',
        'channel_in_app' => 'boolean',
        'channel_push' => 'boolean',
        'channel_email' => 'boolean',
    ];

    public function recipients(): HasMany
    {
        return $this->hasMany(CalendarEventSharedReminderRecipient::class, 'shared_reminder_id');
    }
}
