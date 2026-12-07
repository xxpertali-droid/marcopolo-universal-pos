<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Paginated notification history for the authenticated user.
     * Filters: read (all|unread|read), type.
     */
    public function index(Request $request)
    {
        $query = UserNotification::where('user_id', $request->user()->id);

        $read = $request->query('read');
        if ($read === 'unread') {
            $query->whereNull('read_at');
        } elseif ($read === 'read') {
            $query->whereNotNull('read_at');
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        $query->orderByDesc('created_at');

        $perPage = min((int) $request->query('per_page', 20), 100);
        $items = $query->paginate($perPage)->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => collect($items->items())->map(fn ($n) => $this->serialize($n)),
                'meta' => [
                    'current_page' => $items->currentPage(),
                    'last_page' => $items->lastPage(),
                    'total' => $items->total(),
                    'per_page' => $items->perPage(),
                ],
            ],
        ]);
    }

    public function unreadCount(Request $request)
    {
        $count = UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->count();

        return response()->json(['success' => true, 'data' => ['unread_count' => $count]]);
    }

    public function markRead(Request $request, UserNotification $notification)
    {
        $this->authorizeOwn($request, $notification);
        $notification->markRead();

        return response()->json(['success' => true, 'message' => 'Marked as read.']);
    }

    public function markAllRead(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['success' => true, 'message' => 'All notifications marked as read.']);
    }

    public function destroy(Request $request, UserNotification $notification)
    {
        $this->authorizeOwn($request, $notification);
        $notification->delete();

        return response()->json(['success' => true, 'message' => 'Notification deleted.']);
    }

    public function clearAll(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)->delete();

        return response()->json(['success' => true, 'message' => 'All notifications cleared.']);
    }

    public function preferences(Request $request)
    {
        $user = $request->user();

        if ($request->isMethod('PUT')) {
            $validated = $request->validate([
                'sales' => 'nullable|boolean',
                'purchases' => 'nullable|boolean',
                'payments' => 'nullable|boolean',
                'expenses' => 'nullable|boolean',
                'register' => 'nullable|boolean',
                'low_stock' => 'nullable|boolean',
                'expiry' => 'nullable|boolean',
                'users' => 'nullable|boolean',
                'system' => 'nullable|boolean',
            ]);
            $prefs = array_merge(NotificationService::prefs($user->id), $validated);
            $user->notification_prefs = $prefs;
            $user->save();

            return response()->json(['success' => true, 'message' => 'Preferences saved.', 'data' => ['preferences' => $prefs]]);
        }

        return response()->json(['success' => true, 'data' => ['preferences' => NotificationService::prefs($user->id)]]);
    }

    private function authorizeOwn(Request $request, UserNotification $notification): void
    {
        abort_unless((int) $notification->user_id === (int) $request->user()->id, 403, 'Not your notification.');
    }

    private function serialize(UserNotification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'message' => $n->message,
            'data' => $n->data,
            'branch_id' => $n->branch_id,
            'priority' => $n->priority,
            'read' => $n->read_at !== null,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
