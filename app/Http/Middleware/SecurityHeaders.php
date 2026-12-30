<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser's protections on every answer (BK-29): no sniffing of content types, no framing by another site, the
 * referrer kept to this origin, the powerful browser features off, and HSTS when served over https. The pages' CSP allows
 * only this origin (scripts, styles, fonts, images, connections); the API's answers are data, so theirs forbids everything.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'SAMEORIGIN');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (! $h->has('Content-Security-Policy') && ($csp = $this->policy($request, $response)) !== null) {
            $h->set('Content-Security-Policy', $csp);
        }

        return $response;
    }

    private function policy(Request $request, Response $response): ?string
    {
        if ($request->is('api/docs', 'api/docs/*')) {
            return null;   // Swagger UI: its own scripts and inline styles
        }
        if ($request->is('api/*')) {
            return "default-src 'none'; frame-ancestors 'none'";
        }
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return null;
        }
        // The pages: Vite's assets from this origin (and its dev server in local), inline styles of the Blade views.
        $dev = app()->environment('local') ? ' http://localhost:* http://127.0.0.1:* ws://localhost:* ws://127.0.0.1:*' : '';

        return "default-src 'self'; script-src 'self' 'unsafe-inline'{$dev}; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com{$dev}; "
            ."font-src 'self' data: https://fonts.gstatic.com; img-src 'self' data: blob:; connect-src 'self'{$dev}; "
            ."frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'";
    }
}
