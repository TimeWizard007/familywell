<?php

namespace Modules\Wallet;

use App\Support\Translations;
use Illuminate\Validation\ValidationException;

/**
 * Exact wallet money. Amounts stay decimal strings; IEEE floats are never used.
 */
final class WalletMoney
{
    public const SCALE = 2;

    public static function normalize(?string $raw, string $field = 'amount'): ?string
    {
        if ($raw === null) {
            return null;
        }
        $value = trim(str_replace(',', '.', $raw));
        if ($value === '') {
            return null;
        }
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
            throw ValidationException::withMessages([$field => Translations::get('wallet.amount_invalid')]);
        }
        [$whole, $frac] = array_pad(explode('.', $value, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;

        return $whole.'.'.str_pad($frac, self::SCALE, '0');
    }

    public static function compare(string $left, string $right): int
    {
        return bccomp(self::canon($left), self::canon($right), self::SCALE);
    }

    public static function sub(string $left, string $right): string
    {
        return bcsub(self::canon($left), self::canon($right), self::SCALE);
    }

    public static function add(string $left, string $right): string
    {
        return bcadd(self::canon($left), self::canon($right), self::SCALE);
    }

    public static function isPositive(string $value): bool
    {
        return self::compare($value, '0.00') > 0;
    }

    public static function canon(string $value): string
    {
        return self::normalize($value) ?? '0.00';
    }
}
