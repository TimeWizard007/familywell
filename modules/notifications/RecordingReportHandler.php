<?php

namespace Modules\Notifications;

use Minishlink\WebPush\MessageSentReport;
use NotificationChannels\WebPush\PushSubscription;
use NotificationChannels\WebPush\ReportHandler;
use NotificationChannels\WebPush\WebPushMessageInterface;

class RecordingReportHandler extends ReportHandler
{
    public function handleReport(MessageSentReport $report, PushSubscription $subscription, WebPushMessageInterface $message): void
    {
        PushReportLog::record($report);
        parent::handleReport($report, $subscription, $message);
    }
}
