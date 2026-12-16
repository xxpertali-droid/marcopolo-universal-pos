<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale for the request so validation and other
 * framework messages are returned in the user's chosen language.
 *
 * Locale resolution order:
 *   1. The signed-in user's stored `locale` preference (source of truth — a
 *      user's language persists across requests, devices and logins).
 *   2. The `X-Locale` / `Accept-Language` request header (used for
 *      unauthenticated endpoints such as login, and for the first request
 *      before a preference is saved).
 *   3. 'en' (the default).
 *
 * Supported values mirror the frontend LocaleContext locales exactly:
 * en, roman-ur, ur. Any other value (or a malformed header) falls back to
 * English so a garbage header can never break a request.
 */
class SetLocale
{
    private const SUPPORTED = ['en', 'roman-ur', 'ur'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = null;

        // Resolve the Sanctum user on demand (works even for routes that do not
        // list auth:sanctum in their middleware group). A user's saved
        // preference always wins over a client-declared header.
        if ($user = auth('sanctum')->user()) {
            $locale = $user->locale;
        }

        if (!in_array($locale, self::SUPPORTED, true)) {
            $locale = $request->header('X-Locale') ?? $request->header('Accept-Language');
        }

        app()->setLocale(in_array($locale, self::SUPPORTED, true) ? $locale : 'en');

        return $next($request);
    }
}
