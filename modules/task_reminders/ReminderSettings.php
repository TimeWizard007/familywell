<?php

namespace Modules\TaskReminders;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

/**
 * Family-local hour for date-only task reminders (due_time null). One row per family; until saved,
 * column defaults (09:00) apply so reading never writes.
 */
class ReminderSettings extends Model
{
    use BelongsToFamily;

    protected $table = 'task_reminders_settings';

    protected $fillable = ['family_id', 'send_hour'];

    protected $attributes = ['send_hour' => 9];

    protected $casts = ['send_hour' => 'integer'];

    /** The current family's settings (unsaved defaults when never changed). */
    public static function current(): self
    {
        return self::query()->firstOrNew();
    }
}
