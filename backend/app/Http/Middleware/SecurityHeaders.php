<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds baseline security headers to every response.
 *
 * The API is JSON-only, so a strict CSP (`default-src 'none'`) is safe for
 * JSON responses; HTML responses (the health/welcome pages) get the framing
 * and sniffing headers but not the CSP, so they cannot break inline styles.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];

        $contentType = (string) $response->headers->get('Content-Type', '');
        if (str_contains($contentType, 'application/json') || $request->is('api/*')) {
            $headers['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'none'";
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
