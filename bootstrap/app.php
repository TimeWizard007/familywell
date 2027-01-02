<?php

use App\Http\Middleware\BlockDemo;
use App\Http\Middleware\CaptureFirstTouch;
use App\Http\Middleware\ConfigureTrustedHosts;
use App\Http\Middleware\ConfigureTrustedProxies;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\FillFamilyTimezone;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectInsecureOAuthRedirects;
use App\Http\Middleware\RequireFamily;
use App\Http\Middleware\RequireName;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetActiveFamily;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShareModules;
use App\Http\Middleware\ShareRealtime;
use App\Http\Middleware\ShareTheme;
use App\Http\Middleware\TrackLastSeen;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // MCP server + OAuth routes live outside the `web` group (bearer auth, no session). See routes/mcp.php.
        // routes/board.php: the module-requests board's bearer endpoints, same reasoning.
        // routes/admin.php: admin.familywell.org's bearer endpoints, same reasoning.
        // routes/pricing.php: the public price + intro counter for familywell.org (no session, cacheable).
        then: function () {
            require base_path('routes/mcp.php');
            require base_path('routes/board.php');
            require base_path('routes/admin.php');
            require base_path('routes/pricing.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Forwarded headers are applied only for TRUSTED_PROXIES (see ConfigureTrustedProxies).
        // The previous trust-all default let any client spoof IP, host and HTTPS detection.
        // ConfigureTrustedProxies must run AFTER Laravel's TrustProxies, which otherwise
        // resets the trusted list to empty on every request.
        $middleware->prepend(ConfigureTrustedHosts::class);
        $middleware->append([
            ConfigureTrustedProxies::class,
            SecurityHeaders::class,
            RejectInsecureOAuthRedirects::class,
        ]);

        // Written by the browser (calendar view picker, CalendarController::index), so it can't be encrypted. It only
        // ever holds a view name, which the server checks against a fixed list before using.
        // fw_tz: the browser's IANA zone, also written by the browser (app.tsx); FillFamilyTimezone validates it against
        // the zone list before storing it as a family's zone.
        $middleware->encryptCookies(except: ['fw_calendar_view', 'fw_tz']);

        // A visitor who isn't signed in lands on login. A new account is created from that same
        // email-code page only when a family invitation is already in the session.
        $middleware->redirectGuestsTo(fn () => route('login'));

        // Route-model binding must see the active family. SubstituteBindings otherwise loads
        // BelongsToFamily models with the tenant scope still empty, which is a cross-family IDOR.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: SetActiveFamily::class,
        );

        $middleware->web(append: [
            // SetLocale runs BEFORE HandleInertiaRequests on purpose: Inertia resolves share() at the
            // start of the chain, and the translations once-prop key needs the final locale right
            // then (a closure can't key a once-prop). Only needs the session user, already there.
            SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetActiveFamily::class,
            // Needs the family context: stores an admin's browser zone on a family that has none yet.
            FillFamilyTimezone::class,
            // Signed in without a name (email sign-up): "About you" first. See RequireName.
            RequireName::class,
            ShareTheme::class,
            ShareModules::class,
            ShareRealtime::class,
            // Last active (web) for admin.familywell.org; throttled to one write per user per 5 minutes.
            TrackLastSeen::class,
            // Guests only: the familywell.org visitor id + first-touch source, kept until sign-up adopts them.
            CaptureFirstTouch::class,
        ]);

        // Stripe can't send a CSRF token; the webhook authenticates by its Stripe-Signature instead.
        // Sign in with Apple POSTs back from appleid.apple.com (no token possible); it's protected by the
        // OAuth state in its own encrypted cookie instead (see App\Support\Auth\SocialLogin).
        $middleware->validateCsrfTokens(except: ['stripe/webhook', 'auth/apple/callback', 'internal/calendar-reminder-mail']);

        $middleware->alias([
            'module' => EnsureModuleEnabled::class,
            'family' => RequireFamily::class,
            'not-demo' => BlockDemo::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
