<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Validation\ValidationException;
use Modules\Spending\Currencies;

/** Integer hundredths for every currency, matching Spending. Unknown is null, never zero. */
final class InventoryMoney
{
    public const MAX_MINOR = 100_000_000_00;

    public static function currencies(): array
    {
        return Currencies::ALL;
    }

    public static function fallbackCurrency(): string
    {
        return Currencies::FALLBACK;
    }

    /**
     * Parse a user amount into integer hundredths.
     * Empty/null stays null. Explicit 0 is allowed. Floats are rejected.
     */
    public static function parse(mixed $value, string $field = 'amount'): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return self::assertRange($value, $field);
        }
        if (is_float($value)) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.money_no_float')]);
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        $raw = str_replace([' ', "\u{00A0}"], '', $raw);
        if (str_contains($raw, ',') && ! str_contains($raw, '.')) {
            $raw = str_replace(',', '.', $raw);
        } else {
            $raw = str_replace(',', '', $raw);
        }
        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $raw)) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.money_invalid')]);
        }
        $negative = str_starts_with($raw, '-');
        $raw = ltrim($raw, '-');
        [$major, $frac] = array_pad(explode('.', $raw, 2), 2, '');
        $frac = str_pad($frac, 2, '0');
        $minor = ((int) $major) * 100 + (int) $frac;
        if ($negative) {
            $minor = -$minor;
        }

        return self::assertRange($minor, $field);
    }

    public static function currency(?string $currency, string $field = 'currency'): ?string
    {
        if ($currency === null || trim($currency) === '') {
            return null;
        }
        $code = strtoupper(trim($currency));
        if (! in_array($code, self::currencies(), true)) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.currency_unsupported')]);
        }

        return $code;
    }

    public static function requirePair(?int $amount, ?string $currency, string $amountField, string $currencyField): array
    {
        if ($amount === null && $currency === null) {
            return [null, null];
        }
        if ($amount === null) {
            return [null, $currency];
        }
        if ($currency === null) {
            throw ValidationException::withMessages([$currencyField => Translations::get('inventory.currency_required')]);
        }

        return [$amount, $currency];
    }

    public static function major(?int $minor): ?string
    {
        if ($minor === null) {
            return null;
        }
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);

        return $sign.intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function assertRange(int $minor, string $field): int
    {
        if ($minor < 0 || $minor > self::MAX_MINOR) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.money_range')]);
        }

        return $minor;
    }
}
