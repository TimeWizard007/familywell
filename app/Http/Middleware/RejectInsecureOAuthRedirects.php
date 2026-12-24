<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dynamic client registration must keep working for MCP apps, whose callback hosts are not
 * known in advance. Cleartext http redirects off loopback would leak the authorization code.
 */
class RejectInsecureOAuthRedirects
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('oauth/register') || ! $request->isMethod('POST')) {
            return $next($request);
        }

        foreach ((array) $request->input('redirect_uris', []) as $uri) {
            if (! is_string($uri) || $uri === '') {
                continue;
            }
            $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
            $host = strtolower(trim((string) parse_url($uri, PHP_URL_HOST), '[]'));
            if ($scheme === 'http' && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                return response()->json([
                    'error' => 'invalid_redirect_uri',
                    'error_description' => 'redirect_uris must use https, a loopback http URL, or an allowed custom scheme.',
                ], 400);
            }
        }

        return $next($request);
    }
}
