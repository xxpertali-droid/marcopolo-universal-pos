<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = AuditLog::with('user:id,name,email')->latest('created_at');

        if ($request->filled('action')) {
            $query->where('action', 'like', $request->input('action').'%');
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }
        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($w) use ($q) {
                $w->where('action', 'like', "%{$q}%")
                  ->orWhere('description', 'like', "%{$q}%");
            });
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->input('to').' 23:59:59');
        }

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Audit logs retrieved successfully',
            'data' => [
                'items' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
                'actions' => AuditLog::select('action')
                    ->distinct()
                    ->orderBy('action')
                    ->pluck('action')
                    ->values(),
            ],
        ]);
    }
}
