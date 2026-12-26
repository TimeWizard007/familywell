<?php

namespace Modules\Notifications;

use Illuminate\Database\Eloquent\Model;

final class ChannelLedger
{
    /** @return array<string, mixed> */
    public static function prior(?Model $row): ?array
    {
        if (! $row || ! $row->getAttribute('in_app_status')) {
            return null;
        }

        return [
            'in_app_status' => $row->getAttribute('in_app_status'),
            'in_app_notification_id' => $row->getAttribute('in_app_notification_id'),
            'push_status' => $row->getAttribute('push_status'),
            'push_attempts' => (int) $row->getAttribute('push_attempts'),
            'next_retry_at' => optional($row->getAttribute('next_retry_at'))->toDateTimeString() ?? $row->getAttribute('next_retry_at'),
            'last_push_error' => $row->getAttribute('last_push_error'),
        ];
    }

    public static function due(?Model $row): bool
    {
        $next = $row?->getAttribute('next_retry_at');
        if (! $next) {
            return true;
        }

        return $next <= now();
    }

    /** @return array<string, mixed> */
    public static function stamp(ChannelDeliveryResult $result): array
    {
        return $result->ledger();
    }
}
