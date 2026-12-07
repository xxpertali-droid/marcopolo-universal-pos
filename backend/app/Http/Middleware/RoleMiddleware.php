<?php

namespace App\Http\Middleware;

use App\Support\RoleHierarchy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Enforce a minimum role using the role hierarchy (see RoleHierarchy).
     *
     * Usage: `role:admin`   → any role ranked at/above admin (admin, super_owner).
     *        `role:cashier` → any role ranked at/above cashier (cashier, staff, manager, admin, super_owner).
     *        `role:super_owner` → only super_owner.
     *        `role:admin,super_owner` → comma-separated minimum set (satisfied by any of them).
     *
     * Roles are compared by rank, so a `super_owner` can use admin routes and a
     * `manager`/`staff` cannot. This preserves the existing admin/cashier model
     * while adding a real hierarchy.
     */
    public function handle(Request $request, Closure $next, string $roles): Response
    {
        if (! $request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $allowed = array_filter(array_map('trim', explode(',', $roles)));
        $allowed = $allowed ?: ['super_owner'];

        $ok = false;
        foreach ($allowed as $required) {
            if (RoleHierarchy::satisfies($request->user()->role, $required)) {
                $ok = true;
                break;
            }
        }

        if (! $ok) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - insufficient permissions',
            ], 403);
        }

        return $next($request);
    }
}
