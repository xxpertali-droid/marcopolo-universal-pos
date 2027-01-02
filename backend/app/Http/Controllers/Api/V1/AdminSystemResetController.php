<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SystemResetService;
use Illuminate\Http\Request;

/**
 * System Reset — Super Owner only (Platform Administration → System Management).
 *
 * GET  /admin/system-reset/preview  → exact per-scope record counts
 * POST /admin/system-reset          → validate scope + RESET token, then clear
 *
 * The frontend always creates a full safety backup before calling POST, and
 * aborts if either the preview or the backup fails. This controller re-checks
 * the RESET token server-side so the destructive step can never run without
 * explicit confirmation.
 */
class AdminSystemResetController extends Controller
{
    public function __construct(private SystemResetService $service)
    {
    }

    /**
     * Per-scope record counts for the reset confirmation screen.
     */
    public function preview(Request $request)
    {
        return response()->json(['success' => true, 'data' => $this->service->preview()]);
    }

    /**
     * Execute a reset. Requires the RESET confirmation token and a super-owner
     * session (enforced by the role:super_owner route middleware).
     */
    public function reset(Request $request)
    {
        $data = $request->validate([
            'option' => 'required|in:transactions,business,complete',
            'confirm' => 'required|string',
        ]);

        if (strtoupper(trim((string) $data['confirm'])) !== 'RESET') {
            return response()->json([
                'success' => false,
                'message' => 'Reset aborted: type RESET to confirm.',
            ], 422);
        }

        $result = $this->service->reset($data['option'], $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => 'System reset completed (scope: '.$data['option'].'). '.$result['records'].' records cleared.',
            'data' => $result,
        ]);
    }
}
