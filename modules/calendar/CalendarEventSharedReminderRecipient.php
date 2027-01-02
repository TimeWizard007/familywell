<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class CalendarEventSharedReminderRecipient extends Model
{
    use BelongsToFamily;

    protected $table = 'calendar_event_shared_reminder_recipients';

    protected $fillable = ['family_id', 'shared_reminder_id', 'user_id'];
}
