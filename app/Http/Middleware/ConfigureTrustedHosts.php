<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reject untrusted Host headers in production so generated URLs, signed links and
 * cookies cannot be pointed at an attacker-controlled host. Local and testing keep
 * Laravel's existing leniency (loopback aliases).
 */
class ConfigureTrustedHosts
{
    public function handle(Request $request, Closure $next)
    {
        if (app()->environment('local', 'testing')) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        foreach ($this->allowed() as $allowed) {
            if ($host === $allowed) {
                return $next($request);
            }
        }

        throw new HttpException(400, 'Invalid Host header.');
    }

    /** @return list<string> */
    private function allowed(): array
    {
        $hosts = ['localhost', '127.0.0.1', '::1'];
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (is_string($appHost) && $appHost !== '') {
            $hosts[] = strtolower($appHost);
        }
        foreach (explode(',', (string) config('security.trusted_hosts', '')) as $extra) {
            $extra = strtolower(trim($extra));
            if ($extra !== '') {
                $hosts[] = $extra;
            }
        }

        return array_values(array_unique($hosts));
    }
}
