<?php

namespace Modules\Notifications;

use App\Models\Family;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

// The notifications hook other modules call. A single entry point that both logs the event in-app
// (for the activity feed) and sends a Web Push, respecting each recipient's per-category mute and
// never notifying the actor about their own action. Feature modules call these instead of touching
// the push/notification internals directly.
class Notify
{
    /**
     * Users who can view a shareable entity: everyone in the family for `family` visibility, otherwise
     * just the users with an explicit share row (the owner has one too). This is what makes the feed
     * access-filtered, private items only reach people who can see them.
     *
     * @return Collection<int, User>
     */
    public static function accessibleUsers(Model $entity): Collection
    {
        $familyId = method_exists($entity, 'sharingFamilyId') ? $entity->sharingFamilyId() : ($entity->family_id ?? null);
        if (! $familyId) {
            return collect();
        }
        if (method_exists($entity, 'visibility') && $entity->visibility() === 'family') {
            return Family::find($familyId)?->members ?? collect();
        }

        return User::whereIn('id', $entity->shares->pluck('user_id'))->get();
    }

    /**
     * Notify the given users, minus the actor. Every recipient gets an in-app log row; a Web Push
     * also goes out to those who haven't muted the category (decided in PushAlert::via).
     *
     * @param  iterable<User>  $users
     */
    public static function push(iterable $users, string $category, ?int $exceptUserId, string $title, string $body, string $url): void
    {
        // Best-effort for interactive UI paths: never break the caller's action on a push failure.
        self::tryPush($users, $category, $exceptUserId, $title, $body, $url);
    }

    /**
     * Like push(), but reports whether Notification::send completed without throwing.
     * Empty recipients after filtering → true (nothing to send). On exception → false (reported).
     * Does not prove Web Push reached a device — only that the sync send path did not throw
     * (in-app database channel usually runs first; a later channel failure still yields false).
     *
     * @param  iterable<User>  $users
     * @param  array<string, mixed>  $data
     * @param  list<array{action: string, title: string}>  $actions
     */
    public static function tryPush(
        iterable $users,
        string $category,
        ?int $exceptUserId,
        string $title,
        string $body,
        string $url,
        array $data = [],
        array $actions = [],
    ): bool {
        $recipients = collect($users)
            ->filter(fn (User $u) => (int) $u->id !== (int) $exceptUserId)
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return true;
        }
        $ok = true;
        foreach ($recipients as $user) {
            $result = ChannelDelivery::deliver($user, $category, $title, $body, $url, $data, $actions);
            $ok = $ok && $result->stopped();
        }

        return $ok;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{action: string, title: string}>  $actions
     * @param  array<string, mixed>|null  $prior
     */
    public static function deliver(
        User $user,
        string $category,
        string $title,
        string $body,
        string $url,
        array $data = [],
        array $actions = [],
        ?array $prior = null,
        ?array $channels = null,
    ): ChannelDeliveryResult {
        return ChannelDelivery::deliver($user, $category, $title, $body, $url, $data, $actions, $prior, $channels);
    }

    // Convenience: notify everyone who can access $entity.
    public static function toAccessOf(Model $entity, string $category, ?int $exceptUserId, string $title, string $body, string $url): void
    {
        self::push(self::accessibleUsers($entity), $category, $exceptUserId, $title, $body, $url);
    }
}
