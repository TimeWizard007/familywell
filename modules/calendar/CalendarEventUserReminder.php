<?php

namespace Modules\Calendar;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarEventUserReminder extends Model
{
    use BelongsToFamily;

    protected $table = 'calendar_event_user_reminders';

    protected $fillable = ['family_id', 'event_id', 'user_id', 'offset_minutes'];

    protected $casts = ['offset_minutes' => 'integer'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class, 'event_id');
    }
}
