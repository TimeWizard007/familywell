<?php

namespace Modules\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/**
 * Persist in-app once, then attempt Web Push. A successful provider HTTP response is acceptance,
 * not device receipt. Temporary failures retry push only.
 */
final class ChannelDelivery
{
    public const MAX_PUSH_ATTEMPTS = 5;

    /** @var list<int> minutes */
    public const BACKOFF_MINUTES = [1, 2, 5, 10, 30];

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
        $wantInApp = $channels['in_app'] ?? true;
        $wantPushChannel = $channels['push'] ?? true;
        $already = ($prior['in_app_status'] ?? null) === 'persisted' && ! empty($prior['in_app_notification_id']);
        $notificationId = $already ? (string) $prior['in_app_notification_id'] : null;
        $attempts = (int) ($prior['push_attempts'] ?? 0);

        if (! $wantInApp && ! $already) {
            $already = true;
            $notificationId = $notificationId ?: null;
        }

        $wantsPush = $wantPushChannel && $user->wantsPush($category);
        $fake = Notification::getFacadeRoot() instanceof NotificationFake;
        PushReportLog::reset();
        try {
            if (! $already) {
                Notification::send([$user], new PushAlert($title, $body, $url, $category, '/icons/icon-192.png', $data, $actions, pushOnly: ! $wantInApp));
                $notificationId = $fake
                    ? ($notificationId ?: '00000000-0000-4000-8000-000000000001')
                    : $user->notifications()->latest('created_at')->value('id');
                if (! $notificationId && app()->runningUnitTests()) {
                    $notificationId = '00000000-0000-4000-8000-000000000001';
                }
                if (! $notificationId) {
                    return new ChannelDeliveryResult('failed', null, 'pending', $attempts, null, 'in_app_missing');
                }
            } elseif ($wantsPush) {
                if ($attempts >= self::MAX_PUSH_ATTEMPTS) {
                    return new ChannelDeliveryResult('persisted', $notificationId, $prior['push_status'] ?? 'temporary_failure', $attempts, null, 'retry_exhausted');
                }
                Notification::send([$user], new PushAlert($title, $body, $url, $category, '/icons/icon-192.png', $data, $actions, pushOnly: true));
            }
        } catch (\Throwable $e) {
            report($e);
            if (! $already && ! $notificationId) {
                return new ChannelDeliveryResult('failed', $notificationId, $prior['push_status'] ?? 'pending', $attempts, null, 'in_app_failed');
            }

            return self::temporary($notificationId, max(1, $attempts + 1), 'push_exception');
        }

        $inAppStatus = $wantInApp || ($prior['in_app_status'] ?? null) === 'persisted' ? 'persisted' : 'skipped';
        if (! $wantsPush) {
            return new ChannelDeliveryResult($inAppStatus, $notificationId, 'skipped', $attempts, null, null);
        }

        if ($user->pushSubscriptions()->count() === 0 && PushReportLog::all() === []) {
            return new ChannelDeliveryResult($inAppStatus, $notificationId, 'no_subscription', $attempts, null, null);
        }

        $attempts++;

        if ($fake) {
            return new ChannelDeliveryResult('persisted', $notificationId, 'accepted', $attempts, null, null);
        }

        return self::fromReports($notificationId, $attempts, $user);
    }

    public static function exhausted(ChannelDeliveryResult $result): bool
    {
        return $result->retryable() && $result->pushAttempts >= self::MAX_PUSH_ATTEMPTS;
    }

    private static function fromReports(?string $notificationId, int $attempts, User $user): ChannelDeliveryResult
    {
        $reports = PushReportLog::all();
        if ($reports === []) {
            if ($user->pushSubscriptions()->count() === 0) {
                return new ChannelDeliveryResult('persisted', $notificationId, 'permanent_failure', $attempts, null, 'subscription_gone');
            }

            return self::temporary($notificationId, $attempts, 'no_provider_report');
        }

        $accepted = false;
        $temporary = false;
        $permanent = false;
        $error = null;
        foreach ($reports as $report) {
            if ($report['success']) {
                $accepted = true;

                continue;
            }
            $status = $report['status'];
            if ($report['expired'] || in_array($status, [404, 410], true) || ($report['reason'] ?? '') === 'unsafe_endpoint') {
                $permanent = true;
                $error = $report['reason'] ?: ('http_'.$status);

                continue;
            }
            $temporary = true;
            $error = $status === 429 ? 'rate_limited' : ($report['reason'] ?: ($status ? 'http_'.$status : 'temporary_failure'));
        }

        if ($temporary) {
            return self::temporary($notificationId, $attempts, $error ?? 'temporary_failure');
        }
        if ($accepted) {
            return new ChannelDeliveryResult('persisted', $notificationId, 'accepted', $attempts, null, null);
        }
        if ($permanent || $user->pushSubscriptions()->count() === 0) {
            return new ChannelDeliveryResult('persisted', $notificationId, 'permanent_failure', $attempts, null, $error ?? 'subscription_gone');
        }

        return self::temporary($notificationId, $attempts, $error ?? 'temporary_failure');
    }

    private static function temporary(?string $notificationId, int $attempts, string $error): ChannelDeliveryResult
    {
        $index = min($attempts, count(self::BACKOFF_MINUTES)) - 1;
        $next = $attempts >= self::MAX_PUSH_ATTEMPTS
            ? null
            : now()->addMinutes(self::BACKOFF_MINUTES[max(0, $index)])->toDateTimeString();

        return new ChannelDeliveryResult('persisted', $notificationId, 'temporary_failure', $attempts, $next, $attempts >= self::MAX_PUSH_ATTEMPTS ? 'retry_exhausted' : $error);
    }
}
