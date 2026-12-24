<?php

namespace App\Http\Middleware;

use App\Support\Auth\PassportKeys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Missing or unreadable Passport keys currently throw "Invalid key supplied" (HTTP 500) inside
 * the token guard. Refuse the request first so OAuth/MCP stay disabled instead of erroring, and
 * never treat a missing key as an anonymous session.
 */
class EnsurePassportKeys
{
    public function handle(Request $request, Closure $next): Response
    {
        if (PassportKeys::ready()) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('mcp', 'mcp/*', 'oauth/token', 'oauth/register', 'api/*')) {
            return response()->json(['error' => 'OAuth is not configured.'], 401);
        }

        abort(503, 'OAuth is not configured.');
    }
}
