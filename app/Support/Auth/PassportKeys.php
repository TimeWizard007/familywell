<?php

namespace App\Support\Auth;

use Laravel\Passport\Passport;

/**
 * Passport fails closed when keys are missing: OAuth/MCP must not fall back to anonymous access.
 * Production keys are injected as PASSPORT_* env values; local installs may use storage/oauth-*.key.
 */
final class PassportKeys
{
    public static function ready(): bool
    {
        return self::hasMaterial('private') && self::hasMaterial('public');
    }

    private static function hasMaterial(string $type): bool
    {
        $configured = str_replace('\\n', "\n", (string) (config("passport.{$type}_key") ?? ''));
        if (trim($configured) !== '') {
            return true;
        }

        $path = Passport::keyPath('oauth-'.$type.'.key');

        return is_string($path) && is_readable($path) && filesize($path) > 0;
    }
}
