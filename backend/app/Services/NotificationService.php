<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserNotification;
use App\Support\RoleHierarchy;

/**
 * Centralized creation of in-app notifications triggered by real business
 * events. Every notification is a real row tied to a real recipient user and an
 * optional branch; nothing is faked. Duplicate low-stock / alert notifications
 * for the same subject are suppressed so alerts don't spam.
 */
class NotificationService
{
    /**
     * Notification categories a user can toggle in their preferences.
     */
    public const TYPES = [
        'sales' => ['sale', 'refund'],
        'purchases' => ['purchase'],
        'payments' => ['payment'],
        'expenses' => ['expense'],
        'register' => ['register'],
        'low_stock' => ['low_stock'],
        'expiry' => ['expiry'],
        'users' => ['user'],
        'system' => ['system'],
    ];

    public const DEFAULT_PREFS = [
        'sales' => true, 'purchases' => true, 'payments' => true, 'expenses' => true,
        'register' => true, 'low_stock' => true, 'expiry' => true, 'users' => true, 'system' => true,
    ];

    /**
     * Map a concrete notification type to its preference key.
     */
    public static function prefKey(string $type): string
    {
        foreach (self::TYPES as $key => $types) {
            if (in_array($type, $types, true)) {
                return $key;
            }
        }
        return 'system';
    }

    /**
     * A user's notification preferences (merged over defaults).
     */
    public static function prefs(int $userId): array
    {
        return self::prefsFor(User::find($userId));
    }

    private static function prefsFor(?User $user): array
    {
        $raw = $user ? ($user->notification_prefs ?? []) : [];

        return array_merge(self::DEFAULT_PREFS, is_array($raw) ? $raw : []);
    }

    /**
     * Whether a user wants a given notification type.
     */
    public static function wants(int $userId, string $type): bool
    {
        $prefs = self::prefs($userId);
        return (bool) ($prefs[self::prefKey($type)] ?? true);
    }

    /**
     * Create a notification for a single user (respects preferences).
     *
     * Pass the already-loaded `$user` when the caller has it (e.g. notifyRole)
     * so preferences are read from the model instead of re-querying the users
     * table once per recipient.
     */
    public static function notify(
        int $userId,
        string $type,
        string $title,
        ?string $message = null,
        array $data = [],
        string $priority = 'normal',
        ?int $branchId = null,
        ?string $dedupeKey = null,
        ?User $user = null
    ): ?UserNotification {
        $prefs = $user !== null ? self::prefsFor($user) : self::prefs($userId);
        if (! (bool) ($prefs[self::prefKey($type)] ?? true)) {
            return null;
        }

        if ($dedupeKey !== null) {
            $exists = UserNotification::where('user_id', $userId)
                ->where('type', $type)
                ->whereNull('read_at')
                ->where('data->dedupe_key', $dedupeKey)
                ->exists();
            if ($exists) {
                return null;
            }
            $data['dedupe_key'] = $dedupeKey;
        }

        return UserNotification::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'branch_id' => $branchId,
            'priority' => $priority,
        ]);
    }

    /**
     * Notify all active users matching the given roles, optionally scoped to a
     * branch (users of that branch only) — enforces branch isolation.
     */
    public static function notifyRole(
        array $roles,
        string $type,
        string $title,
        ?string $message = null,
        array $data = [],
        string $priority = 'normal',
        ?int $branchId = null,
        ?string $dedupeKey = null
    ): int {
        $query = User::query()->whereIn('role', $roles)->where('status', 'active');
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $count = 0;
        foreach ($query->get() as $user) {
            if (self::notify($user->id, $type, $title, $message, $data, $priority, $branchId, $dedupeKey, $user)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Notify active admins (optionally scoped to a branch).
     *
     * Hierarchy-aware: any role that satisfies "admin or above" (admin,
     * super_owner) is notified — the same definition User::isAdmin() uses, so a
     * super_owner never silently misses admin notifications.
     */
    public static function notifyAdmins(
        string $type,
        string $title,
        ?string $message = null,
        array $data = [],
        string $priority = 'normal',
        ?int $branchId = null,
        ?string $dedupeKey = null
    ): int {
        return self::notifyRole(RoleHierarchy::rolesAtOrAbove('admin'), $type, $title, $message, $data, $priority, $branchId, $dedupeKey);
    }
}
