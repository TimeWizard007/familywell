<?php

namespace Modules\Calendar;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CalendarReminderSettings extends Model
{
    use BelongsToFamily;

    public const DEFAULT_ALL_DAY_HOUR = 9;

    protected $table = 'calendar_reminder_settings';

    protected $fillable = ['family_id', 'user_id', 'all_day_hour', 'default_offsets', 'muted', 'channel_in_app', 'channel_push', 'channel_email'];

    protected $casts = [
        'all_day_hour' => 'integer',
        'default_offsets' => 'array',
        'muted' => 'boolean',
        'channel_in_app' => 'boolean',
        'channel_push' => 'boolean',
        'channel_email' => 'boolean',
    ];

    public static function forUser(User $user, ?int $familyId = null): self
    {
        $familyId ??= (int) CurrentFamily::id();
        $row = static::query()->where('user_id', $user->id)->where('family_id', $familyId)->first();
        if ($row) {
            return $row;
        }

        return new self([
            'family_id' => $familyId,
            'user_id' => $user->id,
            'all_day_hour' => self::DEFAULT_ALL_DAY_HOUR,
            'default_offsets' => [],
            'muted' => false,
            'channel_in_app' => true,
            'channel_push' => true,
            'channel_email' => false,
        ]);
    }

    /** @return array{allDayHour: int, defaultOffsets: list<int>, muted: bool, channels: array{in_app: bool, push: bool, email: bool}} */
    public static function payload(User $user): array
    {
        $row = self::forUser($user);

        return [
            'allDayHour' => (int) $row->all_day_hour,
            'defaultOffsets' => CalendarReminders::normalizeOffsets($row->default_offsets ?? []),
            'muted' => (bool) $row->muted,
            'channels' => [
                'in_app' => $row->channel_in_app ?? true,
                'push' => $row->channel_push ?? true,
                'email' => (bool) ($row->channel_email ?? false),
            ],
        ];
    }

    /** @param  array{all_day_hour?: mixed, default_offsets?: mixed, muted?: mixed}  $patch */
    public static function merge(User $user, array $patch): array
    {
        $familyId = (int) CurrentFamily::id();
        $allowed = [];
        if (array_key_exists('all_day_hour', $patch)) {
            $hour = $patch['all_day_hour'];
            if (! is_numeric($hour) || (int) $hour < 0 || (int) $hour > 23) {
                throw ValidationException::withMessages(['all_day_hour' => 'all_day_hour']);
            }
            $allowed['all_day_hour'] = (int) $hour;
        }
        if (array_key_exists('default_offsets', $patch)) {
            $allowed['default_offsets'] = CalendarReminders::validatedOffsets($patch['default_offsets']);
        }
        if (array_key_exists('muted', $patch)) {
            if (! is_bool($patch['muted'])) {
                throw ValidationException::withMessages(['muted' => 'muted']);
            }
            $allowed['muted'] = $patch['muted'];
        }
        foreach (['channel_in_app', 'channel_push', 'channel_email'] as $channel) {
            if (array_key_exists($channel, $patch)) {
                if (! is_bool($patch[$channel])) {
                    throw ValidationException::withMessages([$channel => $channel]);
                }
                $allowed[$channel] = $patch[$channel];
            }
        }
        if ($allowed === []) {
            throw ValidationException::withMessages(['settings' => 'settings']);
        }

        DB::transaction(function () use ($user, $familyId, $allowed) {
            $locked = static::query()->where('user_id', $user->id)->where('family_id', $familyId)->lockForUpdate()->first();
            if (! $locked) {
                $locked = static::query()->create([
                    'family_id' => $familyId,
                    'user_id' => $user->id,
                    'all_day_hour' => self::DEFAULT_ALL_DAY_HOUR,
                    'default_offsets' => [],
                    'muted' => false,
                    'channel_in_app' => true,
                    'channel_push' => true,
                    'channel_email' => false,
                ]);
                $locked = static::query()->whereKey($locked->id)->lockForUpdate()->first();
            }
            $locked->fill($allowed)->save();
        });

        CalendarReminderPlanner::replanUser((int) $user->id, $familyId);

        return self::payload($user);
    }
}
