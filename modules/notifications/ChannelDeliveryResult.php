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

    public function inAppSettled(): bool
    {
        return in_array($this->inAppStatus, ['persisted', 'skipped'], true);
    }

    /** In-app is stored and push is terminal. Provider acceptance is not device receipt. */
    public function complete(): bool
    {
        return $this->inAppSettled() && in_array($this->pushStatus, [
            'skipped',
            'no_subscription',
            'accepted',
            'permanent_failure',
        ], true);
    }

    public function retryable(): bool
    {
        return $this->inAppSettled() && $this->pushStatus === 'temporary_failure' && $this->lastPushError !== 'retry_exhausted';
    }

    public function stopped(): bool
    {
        return $this->complete() || ($this->inAppSettled() && $this->lastPushError === 'retry_exhausted');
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
