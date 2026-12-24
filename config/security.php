<?php

$production = env('APP_ENV', 'production') === 'production';

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Empty (the default) means forwarded headers are ignored. Set a comma-separated
    | list of proxy IPs or CIDRs that actually sit in front of the app. "*" trusts the
    | immediate peer only and must be an explicit operator choice. Do not put a
    | deployment-specific Docker subnet in source.
    |
    */

    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    /*
    | Extra Host values accepted in production, comma-separated. APP_URL's host,
    | localhost and loopback are always included.
    */

    'trusted_hosts' => env('APP_TRUSTED_HOSTS', ''),

    /*
    | Public demo login. Off in production unless DEMO_ENABLED=true.
    */

    'demo_enabled' => filter_var(env('DEMO_ENABLED', $production ? 'false' : 'true'), FILTER_VALIDATE_BOOLEAN),

    /*
    | Temporary reviewer password login. Off in production unless AUTH_PASSWORD_LOGIN=true.
    */

    'password_login' => filter_var(env('AUTH_PASSWORD_LOGIN', $production ? 'false' : 'true'), FILTER_VALIDATE_BOOLEAN),

    /*
    | When password login is enabled, production only accepts these addresses (comma-separated).
    | Empty in local/testing keeps existing reviewer and factory accounts working.
    */

    'password_login_emails' => array_values(array_filter(array_map(
        'strtolower',
        array_map('trim', explode(',', (string) env('AUTH_PASSWORD_LOGIN_EMAILS', $production ? 'demo@familywell.co' : '')))
    ))),

    /*
    | CSP starts report-only so a missed asset cannot take production down. Set
    | CSP_REPORT_ONLY=false only after an enforcing policy has been verified.
    */

    'csp_report_only' => filter_var(env('CSP_REPORT_ONLY', 'true'), FILTER_VALIDATE_BOOLEAN),

];
