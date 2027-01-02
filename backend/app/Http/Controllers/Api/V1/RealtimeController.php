<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\RealtimeService;
use Illuminate\Http\Request;

/**
 * Authorizes a WebSocket subscription.
 *
 * The fan-out server calls this endpoint with the client's bearer token before
 * adding it to a channel. Only an authenticated user of THIS install may
 * subscribe, and the channel is derived from the install key — so one
 * business can never receive another business's config (tenant isolation).
 * The active vertical is returned too so the client can verify the payload it
 * receives matches the business it is showing (defense in depth).
 */
class RealtimeController extends Controller
{
    public function authorize(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        // Realtime config pushes are a staff-only feature. A self-registered
        // `customer` (or rider) must not be able to subscribe to the install's
        // config channel.
        if (! $user->isCashier()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized - insufficient permissions'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'allowed' => true,
                'channel' => RealtimeService::channel(),
                'scope' => Setting::activeBusinessType(),
            ],
        ]);
    }
}
