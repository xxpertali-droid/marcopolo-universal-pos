<?php

namespace App\Support;

/**
 * Single source of truth for the user-role hierarchy.
 *
 * Ranks are strictly ordered (higher = more privilege):
 *   super_owner > admin > manager > staff > cashier > restaurant_owner > rider > customer
 *
 * A middleware requirement like `role:admin` is satisfied by any role whose rank
 * is at or above `admin` (so `super_owner` also passes, but `manager` does not).
 * A requirement like `role:super_owner` is satisfied only by `super_owner`.
 *
 * The role names match the `users.role` ENUM and the frontend `ROLE_LABELS`, so
 * the backend and frontend agree on the same role set.
 */
class RoleHierarchy
{
    public const RANKS = [
        'customer' => 0,
        'rider' => 1,
        'restaurant_owner' => 2,
        'cashier' => 3,
        'staff' => 4,
        'manager' => 5,
        'admin' => 6,
        'super_owner' => 7,
    ];

    /** Numeric rank of a role (unknown roles rank below everyone). */
    public static function rank(?string $role): int
    {
        return self::RANKS[$role] ?? -1;
    }

    /**
     * Whether a user's role satisfies a minimum role requirement (rank >= required).
     * Unknown required roles are treated as the highest bar (only an exact,
     * unknown role never matches).
     */
    public static function satisfies(?string $role, string $required): bool
    {
        return self::rank($role) >= self::rank($required);
    }

    /** Every supported role, in hierarchy order (lowest first). */
    public static function all(): array
    {
        return array_keys(self::RANKS);
    }

    /**
     * Every role whose rank is at or above the given required role.
     * e.g. rolesAtOrAbove('admin') => ['admin','super_owner'].
     *
     * The counterpart of satisfies(): it expands a minimum-role requirement into
     * the concrete role set that satisfies it, so a query like
     * `whereIn('role', RoleHierarchy::rolesAtOrAbove('admin'))` honours the same
     * hierarchy that User::isAdmin()/middleware use — a super_owner is included
     * wherever "admin or above" is intended.
     */
    public static function rolesAtOrAbove(string $required): array
    {
        $min = self::rank($required);

        return array_keys(array_filter(self::RANKS, fn (int $r) => $r >= $min));
    }

    /**
     * The roles an acting user (identified by their own role) may assign to
     * others.
     *
     *   - super_owner may assign any role (including another super_owner, e.g. a
     *     co-owner; the SuperOwnerSeeder still guarantees at least one).
     *   - Anyone else may assign roles AT OR BELOW their own rank (peers and
     *     subordinates — the historical behaviour let an admin create another
     *     admin), but NEVER a super_owner: only the platform owner can grant the
     *     platform-owner role. No privilege escalation past their own level.
     */
    public static function assignableBy(?string $actingRole): array
    {
        if ($actingRole === 'super_owner') {
            return self::all();
        }

        $rank = self::rank($actingRole);
        $allowed = [];
        foreach (self::RANKS as $role => $r) {
            if ($r > 0 && $r <= $rank && $role !== 'super_owner') {
                $allowed[] = $role;
            }
        }

        return $allowed;
    }

    /** Whether an acting user may assign a target role to another user. */
    public static function canAssign(string $actingRole, string $targetRole): bool
    {
        return in_array($targetRole, self::assignableBy($actingRole), true);
    }

    /** Human label for a role (fallback: the value itself). */
    public static function label(?string $role): string
    {
        return match ($role) {
            'super_owner' => 'Super Owner',
            'admin' => 'Business Admin',
            'manager' => 'Manager',
            'staff' => 'Staff',
            'cashier' => 'Cashier',
            'customer' => 'Customer',
            'restaurant_owner' => 'Restaurant Owner',
            'rider' => 'Rider',
            default => (string) $role,
        };
    }
}
