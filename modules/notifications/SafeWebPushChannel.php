<?php

namespace Modules\Notifications;

use App\Support\Security\PublicUrl;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * Refuses client-supplied push endpoints that are not public HTTPS before the provider request.
 * Mixed or private DNS answers are rejected. Device receipt is still not observed.
 */
class SafeWebPushChannel extends WebPushChannel
{
    public function send(mixed $notifiable, Notification $notification): void
    {
        $subscriptions = $notifiable->routeNotificationFor('WebPush', $notification);
        $allowed = [];
        foreach ($subscriptions as $subscription) {
            $endpoint = (string) $subscription->endpoint;
            if (self::endpointAllowed($endpoint)) {
                $allowed[] = $subscription;

                continue;
            }
            PushReportLog::reject($endpoint, 'unsafe_endpoint');
            if (self::endpointDefinitelyUnsafe($endpoint)) {
                $subscription->delete();
            }
        }
        if ($allowed === []) {
            return;
        }

        $notifiable->setRelation('pushSubscriptions', new EloquentCollection($allowed));
        try {
            parent::send($notifiable, $notification);
        } finally {
            $notifiable->setRelation('pushSubscriptions', $subscriptions);
        }
    }

    public static function endpointAllowed(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        return PublicUrl::publicAddresses($host) !== [];
    }

    public static function endpointDefinitelyUnsafe(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return true;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
        }
        $ips = PublicUrl::lookup($host);
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return true;
            }
        }

        return false;
    }
}
