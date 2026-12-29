<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser security headers. CSP is report-only by default (config
 * security.csp_report_only) until an enforcing policy has been verified against
 * Chromium and WebKit, including camera scanning, WASM, PWA and auth.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(self), geolocation=(), screen-wake-lock=(self)');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        $csp = $this->policy($nonce, $request);
        $header = config('security.csp_report_only', true)
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';
        $response->headers->set($header, $csp);
        $this->stripLinkNonces($response);

        return $response;
    }

    /**
     * HTML tags keep the CSP nonce. Repeating it on every Vite Link preload pushed
     * authenticated pages past Node's 16 KiB header limit and is unnecessary for
     * the document policy: a blocked preload still loads from the nonced script tag.
     */
    private function stripLinkNonces(Response $response): void
    {
        $link = $response->headers->get('Link');
        if (! is_string($link) || $link === '' || ! str_contains($link, 'nonce=')) {
            return;
        }

        $stripped = preg_replace('/;\s*nonce="[^"]*"/', '', $link);
        if (is_string($stripped)) {
            $response->headers->set('Link', $stripped);
        }
    }

    private function policy(string $nonce, Request $request): string
    {
        $connect = ["'self'"];
        $reverbHost = config('reverb.public_host');
        if (is_string($reverbHost) && $reverbHost !== '') {
            $connect[] = 'ws://'.$reverbHost;
            $connect[] = 'wss://'.$reverbHost;
            $port = config('reverb.public_port');
            if (filled($port)) {
                $connect[] = 'ws://'.$reverbHost.':'.$port;
                $connect[] = 'wss://'.$reverbHost.':'.$port;
            }
        }

        $script = ["'self'", "'nonce-{$nonce}'", "'wasm-unsafe-eval'"];
        $style = ["'self'", "'unsafe-inline'"];
        $img = ["'self'", 'data:', 'blob:'];
        $font = ["'self'", 'data:'];

        if (filled(config('services.umami.website_id'))) {
            $umami = parse_url((string) config('services.umami.script'), PHP_URL_HOST);
            if (is_string($umami) && $umami !== '') {
                $script[] = 'https://'.$umami;
                $connect[] = 'https://'.$umami;
            }
            $umamiHost = parse_url((string) config('services.umami.host'), PHP_URL_HOST);
            if (is_string($umamiHost) && $umamiHost !== '') {
                $connect[] = 'https://'.$umamiHost;
            }
        }

        return implode('; ', [
            "default-src 'self'",
            'base-uri \'self\'',
            'form-action \'self\' https://accounts.google.com https://appleid.apple.com https://checkout.stripe.com',
            'frame-ancestors \'none\'',
            'object-src \'none\'',
            'script-src '.implode(' ', $script),
            'style-src '.implode(' ', $style),
            'img-src '.implode(' ', $img),
            'font-src '.implode(' ', $font),
            'connect-src '.implode(' ', array_unique($connect)),
            'worker-src \'self\' blob:',
            'media-src \'self\' blob:',
        ]);
    }
}
