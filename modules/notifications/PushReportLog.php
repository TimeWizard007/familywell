<?php

namespace Modules\Notifications;

use Minishlink\WebPush\MessageSentReport;

/** Collects Web Push provider reports for the current send. Not device receipt. */
final class PushReportLog
{
    /** @var list<array{success:bool, expired:bool, status:?int, reason:?string, endpoint:string}> */
    private static array $reports = [];

    public static function reset(): void
    {
        self::$reports = [];
    }

    public static function record(MessageSentReport $report): void
    {
        $response = $report->getResponse();
        self::$reports[] = [
            'success' => $report->isSuccess(),
            'expired' => $report->isSubscriptionExpired(),
            'status' => $response?->getStatusCode(),
            'reason' => $report->getReason(),
            'endpoint' => $report->getEndpoint(),
        ];
    }

    public static function reject(string $endpoint, string $reason): void
    {
        self::$reports[] = [
            'success' => false,
            'expired' => false,
            'status' => null,
            'reason' => $reason,
            'endpoint' => $endpoint,
        ];
    }

    /** @return list<array{success:bool, expired:bool, status:?int, reason:?string, endpoint:string}> */
    public static function all(): array
    {
        return self::$reports;
    }
}
