<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects requests from a deactivated account.
 *
 * Login already refuses inactive users, but an already-issued Sanctum token
 * would otherwise keep working after the account is deactivated (and Sanctum
 * tokens never expire by default). Applied to every authenticated API group so
 * deactivation takes effect on the next request.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Account is not active',
            ], 403);
        }

        return $next($request);
    }
}
