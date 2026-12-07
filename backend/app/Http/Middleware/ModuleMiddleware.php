<?php

namespace App\Http\Middleware;

use App\Support\BusinessType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforce that a feature/module is enabled for the CURRENTLY ACTIVE business
 * type before the route is reached.
 *
 * Usage:
 *   `module:tables`          → 403 unless the active business type enables `tables`
 *   `module:batches,serials` → 403 unless BOTH modules are enabled
 *
 * The active business type is resolved from the persisted `business_type`
 * setting (Setting::activeBusinessType()), the same single enforcement point
 * used to scope every catalog query. If the module is not in the active type's
 * module map, the route is blocked with a 403 — this is what keeps a grocery
 * store from reaching the restaurant tables/KDS API, a restaurant from the
 * pharmacy prescriptions API, etc.
 *
 * Because the frontend already hides these vertical menu items via
 * `visibleNav(activeModules)`, this middleware closes the gap: a user can no
 * longer reach a disabled module by typing its URL or replaying an API call.
 */
class ModuleMiddleware
{
    public function handle(Request $request, Closure $next, string $modules): Response
    {
        if (! $request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $required = array_values(array_filter(array_map('trim', explode(',', $modules))));
        $required = $required ?: ['__none__'];

        foreach ($required as $module) {
            if (! BusinessType::activeModuleEnabled($module)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This feature ('.BusinessType::moduleLabel($module).') is not enabled for the current business type.',
                ], 403);
            }
        }

        return $next($request);
    }
}
