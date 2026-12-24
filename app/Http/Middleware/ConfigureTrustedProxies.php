<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Apply the configured trusted-proxy list. Unconfigured, forwarded headers from the
 * client are ignored so X-Forwarded-For cannot spoof rate-limit identity or HTTPS.
 */
class ConfigureTrustedProxies
{
    public function handle(Request $request, Closure $next)
    {
        $headers = SymfonyRequest::HEADER_X_FORWARDED_FOR
            | SymfonyRequest::HEADER_X_FORWARDED_HOST
            | SymfonyRequest::HEADER_X_FORWARDED_PORT
            | SymfonyRequest::HEADER_X_FORWARDED_PROTO
            | SymfonyRequest::HEADER_X_FORWARDED_PREFIX
            | SymfonyRequest::HEADER_X_FORWARDED_AWS_ELB;

        $raw = trim((string) config('security.trusted_proxies', ''));
        if ($raw === '*') {
            $proxies = [$request->server->get('REMOTE_ADDR') ?: '127.0.0.1'];
        } elseif ($raw === '') {
            $proxies = [];
        } else {
            $proxies = array_values(array_filter(array_map('trim', explode(',', $raw))));
        }

        $request::setTrustedProxies($proxies, $headers);

        return $next($request);
    }
}
