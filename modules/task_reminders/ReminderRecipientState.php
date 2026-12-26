<?php

namespace Modules\TaskReminders;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-recipient outcome for a delivery. Allows P2 to suppress one user's scheduled
 * reminder while snoozed without affecting other authorized recipients.
 */
class ReminderRecipientState extends Model
{
    use BelongsToFamily;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_SUPPRESSED = 'suppressed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'task_reminders_recipient_states';

    protected $fillable = [
        'family_id',
        'delivery_id',
        'user_id',
        'status',
        'sent_at',
        'in_app_status',
        'in_app_notification_id',
        'push_status',
        'push_attempts',
        'next_retry_at',
        'last_push_error',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'push_attempts' => 'integer',
        'next_retry_at' => 'datetime',
    ];

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(ReminderDelivery::class, 'delivery_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
