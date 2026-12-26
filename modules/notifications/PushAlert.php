<?php

namespace Modules\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

// One generic notification reused for every trigger. It always writes to the in-app log (the
// `database` channel), and additionally sends a Web Push unless the recipient muted this category.
// Optional $data / $actions are progressive enhancement for reminder confirm flows (FW-003 P4).
class PushAlert extends Notification
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{action: string, title: string}>  $actions
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $url = '/dashboard',
        public ?string $category = null,
        // The picture next to the text (Android, desktop). iOS always shows the app icon instead.
        public string $icon = '/icons/icon-192.png',
        public array $data = [],
        public array $actions = [],
        public bool $pushOnly = false,
        public bool $inAppOnly = false,
    ) {}

    /**
     * Always log in-app; push only when the recipient wants this category. This is what makes
     * "mute" stop the phone buzz while keeping the item in the in-app feed.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if ($this->pushOnly) {
            return [SafeWebPushChannel::class];
        }
        $channels = ['database'];
        if (! $this->inAppOnly && (! $this->category || ! method_exists($notifiable, 'wantsPush') || $notifiable->wantsPush($this->category))) {
            $channels[] = SafeWebPushChannel::class;
        }

        return $channels;
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $message = (new WebPushMessage)
            ->title($this->title)
            ->body($this->body)
            ->icon($this->icon)
            ->badge('/icons/icon-192.png')
            ->data(array_merge([
                'url' => $this->url,
                'category' => $this->category,
                'categoryLabel' => $this->category ? NotificationCategories::label($this->category) : null,
            ], $this->data));

        foreach ($this->actions as $action) {
            if (! empty($action['action']) && ! empty($action['title'])) {
                $message->action((string) $action['title'], (string) $action['action']);
            }
        }

        // Unique tag per notification so every action shows as its OWN OS notification with its own
        // title/body, instead of same-category ones collapsing into a "N new updates" summary. The id
        // is assigned when the notification is actually sent (null only in isolated unit construction).
        if ($notification->id) {
            $message->tag($notification->id);
        }

        return $message;
    }

    /** The in-app log row payload. @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return array_merge([
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'category' => $this->category,
            'categoryLabel' => $this->category ? NotificationCategories::label($this->category) : null,
            'actions' => $this->actions,
        ], $this->data);
    }
}
