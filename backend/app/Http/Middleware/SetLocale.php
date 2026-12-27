<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale from the authenticated user's language preference
 * (or the business default) so API validation messages are translated.
 *
 * The backend ships lang/en + lang/ur (Urdu script). The `roman-ur` preference
 * has no separate backend language file — it uses the English messages (the
 * frontend already transliterates its own UI), so a roman-ur user never sees a
 * broken or untranslated backend message.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->user()?->locale
            ?: \App\Models\Setting::value('locale', 'en');

        // Only 'ur' has a dedicated backend language file; 'en' and 'roman-ur'
        // both resolve to English server-side messages.
        app()->setLocale($locale === 'ur' ? 'ur' : 'en');

        return $next($request);
    }
}
