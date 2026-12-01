<?php

namespace Modules\TaskReminders;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One scheduled (or snooze-wake) fire identity in the FW-003 delivery ledger.
 * Shared series slots have user_id null; per-user snooze wakes set user_id.
 */
class ReminderDelivery extends Model
{
    use BelongsToFamily;

    public const SERIES_PRE = 'pre';

    public const SERIES_DUE = 'due';

    public const SERIES_OVERDUE = 'overdue';

    public const SERIES_SNOOZE = 'snooze';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'task_reminders_deliveries';

    protected $fillable = [
        'family_id',
        'task_id',
        'rule_id',
        'occurrence_key',
        'series',
        'seq',
        'user_id',
        'delivery_key',
        'fire_at',
        'status',
        'sent_at',
    ];

    protected $casts = [
        'seq' => 'integer',
        'fire_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ReminderRule::class, 'rule_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipientStates(): HasMany
    {
        return $this->hasMany(ReminderRecipientState::class, 'delivery_id');
    }

    /**
     * Stable unique key: taskId|occurrence|series|seq[|u{userId}].
     * Task id is required — occurrence keys alone collide across tasks and families.
     */
    public static function makeKey(int $taskId, string $occurrenceKey, string $series, int $seq, ?int $userId = null): string
    {
        $key = $taskId.'|'.$occurrenceKey.'|'.$series.'|'.$seq;

        return $userId ? $key.'|u'.$userId : $key;
    }
}
