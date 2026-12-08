<?php

namespace App\Http\Middleware;

use App\Support\BusinessType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforce that a persisted business option (flag) is enabled before a route is
 * reached. This is the runtime counterpart of the static `module:` gate: a
 * module is a fixed capability of the business TYPE (e.g. `tables`), while a
 * flag is a toggle an admin can switch on/off on the Settings page.
 *
 * Usage:
 *   `flag:kitchen_display_enabled` → 403 unless the setting is enabled
 *   `flag:delivery_enabled,table_service_enabled` → 403 unless BOTH are on
 *
 * Disabling a flag never deletes data — it only hides/blocks the feature (403
 * for direct API calls, hidden menu/buttons for UI users). Unknown flags fail
 * closed (BusinessType::activeFlagEnabled returns false), so a typo'd key
 * blocks rather than silently exposes the feature.
 */
class FlagMiddleware
{
    public function handle(Request $request, Closure $next, string $flags): Response
    {
        if (! $request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        foreach (array_filter(array_map('trim', explode(',', $flags))) as $flag) {
            if (! BusinessType::activeFlagEnabled($flag)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This feature is disabled in the business settings.',
                ], 403);
            }
        }

        return $next($request);
    }
}
