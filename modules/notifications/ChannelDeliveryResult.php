<?php

namespace Modules\Notifications;

final class ChannelDeliveryResult
{
    public function __construct(
        public readonly string $inAppStatus,
        public readonly ?string $inAppNotificationId,
        public readonly string $pushStatus,
        public readonly int $pushAttempts,
        public readonly ?string $nextRetryAt,
        public readonly ?string $lastPushError,
    ) {}

    public function inAppPersisted(): bool
    {
        return $this->inAppStatus === 'persisted';
    }

    /** In-app is stored and push is terminal. Provider acceptance is not device receipt. */
    public function complete(): bool
    {
        return $this->inAppPersisted() && in_array($this->pushStatus, [
            'skipped',
            'no_subscription',
            'accepted',
            'permanent_failure',
        ], true);
    }

    public function retryable(): bool
    {
        return $this->inAppPersisted() && $this->pushStatus === 'temporary_failure' && $this->lastPushError !== 'retry_exhausted';
    }

    public function stopped(): bool
    {
        return $this->complete() || ($this->inAppPersisted() && $this->lastPushError === 'retry_exhausted');
    }

    /** @return array<string, mixed> */
    public function ledger(): array
    {
        return [
            'in_app_status' => $this->inAppStatus,
            'in_app_notification_id' => $this->inAppNotificationId,
            'push_status' => $this->pushStatus,
            'push_attempts' => $this->pushAttempts,
            'next_retry_at' => $this->nextRetryAt,
            'last_push_error' => $this->lastPushError,
        ];
    }
}
