<?php

namespace Modules\Calendar;

use App\Models\Family;
use App\Models\User;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Validation\ValidationException;

final class CalendarEventVisibility
{
    public const FAMILY = 'family';

    public const SELECTED = 'invited';

    public const PRIVATE = 'private';

    /** @var list<string> */
    public const VALUES = [self::FAMILY, self::SELECTED, self::PRIVATE];

    /**
     * @param  list<int>  $viewerIds
     */
    public static function apply(CalendarEvent $event, User $actor, string $visibility, array $viewerIds = []): void
    {
        if (! in_array($visibility, self::VALUES, true)) {
            throw ValidationException::withMessages(['visibility' => 'visibility']);
        }

        $event->setVisibility($visibility);
        $ownerId = (int) ($event->created_by ?: $actor->id);
        $event->shares()->where('role', '!=', 'owner')->delete();
        $event->shares()->updateOrCreate(['user_id' => $ownerId], ['role' => 'owner']);

        if ($visibility !== self::SELECTED) {
            CalendarReminderPlanner::cancelPendingForEvent((int) $event->id);
            CalendarReminderPlanner::planEvent($event->fresh() ?? $event);

            return;
        }

        $family = Family::find(CurrentFamily::id() ?: $event->family_id);
        $allowed = $family ? $family->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : [];
        $ids = collect($viewerIds)->map(fn ($id) => (int) $id)->unique()->reject(fn ($id) => $id === $ownerId)->values();
        foreach ($ids as $id) {
            if (! in_array($id, $allowed, true)) {
                throw ValidationException::withMessages(['viewer_ids' => 'viewer_ids']);
            }
            $event->shares()->updateOrCreate(['user_id' => $id], ['role' => 'viewer', 'invited_by' => $actor->id]);
        }

        CalendarReminderPlanner::cancelPendingForEvent((int) $event->id);
        CalendarReminderPlanner::planEvent($event->fresh() ?? $event);
    }

    /** @return list<int> */
    public static function viewerIds(CalendarEvent $event): array
    {
        if ($event->visibility() !== self::SELECTED) {
            return [];
        }

        return $event->shares()->where('role', '!=', 'owner')->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
