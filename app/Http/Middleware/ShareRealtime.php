<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentFamily;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

class ShareRealtime
{
    public function handle(Request $request, Closure $next)
    {
        // Reverb connection config for the browser, resolved per request (Octane-safe).
        // Public host/port/scheme may differ from the server-to-server values.
        View::share('reverb', [
            'key' => config('broadcasting.connections.reverb.key'),
            'host' => config('reverb.public_host', 'localhost'),
            'port' => (int) config('reverb.public_port', 8080),
            'scheme' => config('reverb.public_scheme', 'http'),
        ]);
        View::share('activeFamilyId', CurrentFamily::id());

        return $next($request);
    }
}
