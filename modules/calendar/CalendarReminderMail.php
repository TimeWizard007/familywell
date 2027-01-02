<?php

namespace Modules\Calendar;

use App\Models\User;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class CalendarReminderMail
{
    public const MAX_ATTEMPTS = 5;

    /** @var list<int> */
    public const BACKOFF_MINUTES = [1, 2, 5, 10, 30];

    /**
     * @return array{status: string, attempts: int, next_retry_at: ?string, error: ?string}
     */
    public static function send(User $user, CalendarEvent $event, CalendarReminderDelivery $delivery, int $offsetMinutes, ?array $prior = null): array
    {
        $attempts = (int) ($prior['email_attempts'] ?? 0);
        if (($prior['email_status'] ?? null) === 'accepted') {
            return ['status' => 'accepted', 'attempts' => $attempts, 'next_retry_at' => null, 'error' => null];
        }
        if ($attempts >= self::MAX_ATTEMPTS) {
            return ['status' => 'permanent_failure', 'attempts' => $attempts, 'next_retry_at' => null, 'error' => 'retry_exhausted'];
        }
        if (! $user->hasVerifiedEmail() || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'skipped', 'attempts' => $attempts, 'next_retry_at' => null, 'error' => 'unverified'];
        }

        $payload = self::content($user, $event, $delivery, $offsetMinutes);
        $payload['delivery_id'] = (string) $delivery->id;
        try {
            if (self::shouldHandoff()) {
                self::handoff($user, $payload);
            } else {
                self::deliverLocal($user->email, $payload);
            }
        } catch (\Throwable $e) {
            if (! self::shouldHandoff()) {
                try {
                    self::handoff($user, $payload);
                } catch (\Throwable $handoff) {
                    Log::warning('calendar reminder email failed', [
                        'delivery_id' => $delivery->id,
                        'user_id' => $user->id,
                        'error' => 'transport',
                    ]);

                    return self::temporary($attempts + 1, 'transport');
                }
            } else {
                Log::warning('calendar reminder email failed', [
                    'delivery_id' => $delivery->id,
                    'user_id' => $user->id,
                    'error' => 'transport',
                ]);

                return self::temporary($attempts + 1, 'transport');
            }
        }

        return ['status' => 'accepted', 'attempts' => $attempts + 1, 'next_retry_at' => null, 'error' => null];
    }

    /** @param  array<string, string>  $payload */
    public static function deliverLocal(string $email, array $payload): void
    {
        Mail::send(['html' => 'mail.calendar-reminder', 'text' => 'mail.calendar-reminder-text'], $payload, function ($message) use ($email, $payload) {
            $message->to($email)->subject($payload['subject']);
        });
    }

    /** @return array<string, string> */
    public static function content(User $user, CalendarEvent $event, CalendarReminderDelivery $delivery, int $offsetMinutes): array
    {
        $locale = (string) ($user->locale ?? 'en');
        $private = $event->visibility() === CalendarEventVisibility::PRIVATE;
        $title = $private
            ? Translations::get('calendar.reminder_private_title', $locale)
            : $event->title;
        $subject = strtr(Translations::get('calendar.reminder_email_subject', $locale), [':title' => $title]);
        $when = self::whenText($event, $delivery->occurrence_key, $locale);
        $relative = self::relativeText($offsetMinutes, $locale);
        $url = rtrim((string) config('app.url'), '/').$event->url();

        return [
            'locale' => $locale,
            'subject' => self::safeHeader($subject),
            'preview' => $private
                ? Translations::get('calendar.reminder_private_preview', $locale)
                : $relative,
            'heading' => $private ? Translations::get('calendar.reminder_private_title', $locale) : $title,
            'when' => $when,
            'relative' => $relative,
            'url' => $url,
            'open' => Translations::get('calendar.reminder_email_open', $locale),
            'prefs' => Translations::get('calendar.reminder_email_prefs', $locale),
            'settings_url' => rtrim((string) config('app.url'), '/').'/settings/notifications',
            'settings' => Translations::get('calendar.reminder_email_settings', $locale),
            'logo' => asset('images/email/logo.png'),
        ];
    }

    public static function sign(int $deliveryId, int $userId, int $timestamp): string
    {
        return hash_hmac('sha256', $deliveryId.'|'.$userId.'|'.$timestamp, (string) config('app.key'));
    }

    private static function shouldHandoff(): bool
    {
        return (bool) config('familywell.calendar_mail_handoff', false);
    }

    /** @param  array<string, string>  $payload */
    private static function handoff(User $user, array $payload): void
    {
        $base = rtrim((string) config('familywell.internal_url', 'http://familywell-app:8000'), '/');
        $timestamp = time();
        $deliveryId = (int) ($payload['delivery_id'] ?? 0);
        $response = Http::timeout(10)
            ->acceptJson()
            ->post($base.'/internal/calendar-reminder-mail', [
                'delivery_id' => $deliveryId,
                'user_id' => $user->id,
                'timestamp' => $timestamp,
                'signature' => self::sign($deliveryId, (int) $user->id, $timestamp),
            ]);
        if (! $response->successful()) {
            throw new \RuntimeException('handoff_failed');
        }
    }

    private static function whenText(CalendarEvent $event, string $occurrence, string $locale): string
    {
        $tz = FamilyClock::zone((int) $event->family_id);
        $date = CarbonImmutable::parse($occurrence, $tz)->locale($locale)->isoFormat('ddd D MMM YYYY');
        if (! $event->start_time) {
            return $date.' · '.Translations::get('calendar.all_day', $locale);
        }

        return $date.' · '.substr((string) $event->start_time, 0, 5);
    }

    private static function relativeText(int $offset, string $locale): string
    {
        if ($offset === 0) {
            return Translations::get('calendar.reminder_email_now', $locale);
        }
        if ($offset % 10080 === 0) {
            return strtr(Translations::get('calendar.reminder_email_weeks', $locale), [':count' => (string) ($offset / 10080)]);
        }
        if ($offset % 1440 === 0) {
            return strtr(Translations::get('calendar.reminder_email_days', $locale), [':count' => (string) ($offset / 1440)]);
        }
        if ($offset % 60 === 0) {
            return strtr(Translations::get('calendar.reminder_email_hours', $locale), [':count' => (string) ($offset / 60)]);
        }

        return strtr(Translations::get('calendar.reminder_email_minutes', $locale), [':count' => (string) $offset]);
    }

    private static function safeHeader(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }

    /** @return array{status: string, attempts: int, next_retry_at: ?string, error: ?string} */
    private static function temporary(int $attempts, string $error): array
    {
        $index = min($attempts, count(self::BACKOFF_MINUTES)) - 1;

        return [
            'status' => $attempts >= self::MAX_ATTEMPTS ? 'permanent_failure' : 'temporary_failure',
            'attempts' => $attempts,
            'next_retry_at' => $attempts >= self::MAX_ATTEMPTS ? null : now()->addMinutes(self::BACKOFF_MINUTES[max(0, $index)])->toDateTimeString(),
            'error' => $attempts >= self::MAX_ATTEMPTS ? 'retry_exhausted' : $error,
        ];
    }
}
