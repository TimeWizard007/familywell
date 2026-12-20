<?php

namespace Modules\Vehicles;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Spending\Currencies;

/**
 * Verified FX for fuel-card allowance accounting. Unlike Spending's Fx, this never returns a
 * silent 1:1 fallback. A missing rate is null and the caller must resolve it (manual settled
 * amount in card currency, or retry when a verified historical rate exists).
 */
final class FuelFx
{
    public const STATUS_SAME = 'same';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_MANUAL = 'manual';

    public const STATUS_UNRESOLVED = 'unresolved';

    /**
     * @return array{status:string, money_minor:?int, rate:?string}
     */
    public static function resolve(
        int $amountMinor,
        string $from,
        string $to,
        ?string $date,
        ?int $settledMinor = null,
    ): array {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return ['status' => self::STATUS_SAME, 'money_minor' => $amountMinor, 'rate' => '1'];
        }

        if ($settledMinor !== null) {
            if ($settledMinor < 0) {
                throw new \InvalidArgumentException('Settled amount must be zero or positive');
            }

            return ['status' => self::STATUS_MANUAL, 'money_minor' => $settledMinor, 'rate' => null];
        }

        $rate = self::verifiedRate($from, $to, $date);
        if ($rate === null) {
            return ['status' => self::STATUS_UNRESOLVED, 'money_minor' => null, 'rate' => null];
        }

        return [
            'status' => self::STATUS_VERIFIED,
            'money_minor' => FuelMoney::convertMinor($amountMinor, $rate),
            'rate' => $rate,
        ];
    }

    /** Decimal rate string, or null when neither source can verify a conversion. */
    public static function verifiedRate(string $from, string $to, ?string $date = null): ?string
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if ($from === $to) {
            return '1';
        }
        if (! in_array($from, Currencies::ALL, true) || ! in_array($to, Currencies::ALL, true)) {
            return null;
        }

        $key = 'fuel-fx:'.$from.':'.$to.':'.($date ?? 'latest');
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $rate = self::fetchFrankfurter($from, $to, $date) ?? ($date ? null : self::fetchOpenErApi($from, $to));
        if ($rate === null) {
            return null;
        }

        Cache::put($key, $rate, $date ? now()->addDays(30) : now()->addHours(12));

        return $rate;
    }

    private static function fetchFrankfurter(string $from, string $to, ?string $date): ?string
    {
        try {
            $path = $date ?: 'latest';
            $response = Http::timeout(8)->get("https://api.frankfurter.dev/v1/{$path}", [
                'base' => $from,
                'symbols' => $to,
            ]);
            $rate = $response->json("rates.{$to}");
            if (is_numeric($rate) && (float) $rate > 0) {
                return self::rateString($rate);
            }
        } catch (\Throwable $e) {
            Log::warning('fuel fx frankfurter failed', ['e' => $e->getMessage()]);
        }

        return null;
    }

    private static function fetchOpenErApi(string $from, string $to): ?string
    {
        try {
            $response = Http::timeout(8)->get("https://open.er-api.com/v6/latest/{$from}");
            $rate = $response->json("rates.{$to}");
            if (is_numeric($rate) && (float) $rate > 0) {
                return self::rateString($rate);
            }
        } catch (\Throwable $e) {
            Log::warning('fuel fx fallback failed', ['e' => $e->getMessage()]);
        }

        return null;
    }

    private static function rateString(mixed $rate): string
    {
        return FuelVolume::trimDecimal(FuelVolume::roundHalfUp((string) $rate, 8));
    }
}
