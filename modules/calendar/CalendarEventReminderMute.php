<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class CalendarEventReminderMute extends Model
{
    use BelongsToFamily;

    protected $table = 'calendar_event_reminder_mutes';

    protected $fillable = ['family_id', 'event_id', 'user_id'];
}
