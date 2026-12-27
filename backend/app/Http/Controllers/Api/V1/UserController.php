<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Models\User;
use App\Services\AuditService;
use App\Support\RoleHierarchy;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    use HandlesBulkActions;
    public function index()
    {
        $users = User::select('id', 'name', 'email', 'phone', 'role', 'status', 'branch_id', 'created_at')
            ->where(\App\Models\Setting::activeBusinessScope())
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Users retrieved successfully',
            'data' => $users,
        ]);
    }

    public function store(StoreUserRequest $request)
    {
        $role = $request->role;

        // Server-side RBAC: an actor may only grant roles their own rank permits,
        // and only the super owner may create another super owner. This is
        // enforced here (not just in the UI) so a crafted request cannot
        // escalate privileges.
        if (! RoleHierarchy::canAssign($request->user()->role, $role)) {
            return response()->json([
                'success' => false,
                'message' => 'You may not assign the "'.$role.'" role.',
            ], 403);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),
            'role' => $role,
            'status' => $request->input('status', 'active'),
            'branch_id' => $request->input('branch_id'),
            'business_type' => \App\Models\Setting::activeBusinessType(),
        ]);

        \App\Events\UserAccountChanged::dispatch($user, 'created', $request->user());
        app(AuditService::class)->log('user.created', $request->user()->id, ['email' => $user->email, 'role' => $user->role], 'User created', User::class, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User created successfully',
            'data' => $user->makeHidden(['password']),
        ], 201);
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $data = $request->only(['name', 'email', 'phone', 'role', 'status', 'branch_id']);
        // New/edited users always belong to the active business vertical.
        $data['business_type'] = \App\Models\Setting::activeBusinessType();
        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        // Server-side RBAC: role changes are subject to the same grant rules as
        // creation (a peer can never promote to super_owner, an admin cannot
        // create another admin, and nobody may demote the last super owner).
        if (array_key_exists('role', $data)) {
            // Only the super owner may ever change another super owner's role.
            if ($user->isSuperOwner() && ! $request->user()->isSuperOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the super owner can change another super owner\'s role.',
                ], 403);
            }

            if (! RoleHierarchy::canAssign($request->user()->role, $data['role'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'You may not assign the "'.$data['role'].'" role.',
                ], 403);
            }

            // Protect the last super_owner from being demoted by anyone.
            if ($user->isSuperOwner() && $data['role'] !== 'super_owner') {
                $superOwnerCount = User::where('role', 'super_owner')->where('status', 'active')->count();
                if ($superOwnerCount <= 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot demote the last super owner.',
                    ], 422);
                }
            }
        }

        // Guard: prevent demoting the last active admin (hierarchy-aware: an
        // admin-level account includes any super_owner, so the platform owner
        // can never be left without an administrator).
        if (($data['role'] ?? $user->role) !== 'admin' && $user->isAdmin()) {
            $adminCount = User::whereIn('role', ['admin', 'super_owner'])->where('status', 'active')->count();
            if ($adminCount <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot remove the last active admin',
                ], 422);
            }
        }

        $user->update($data);

        \App\Events\UserAccountChanged::dispatch($user, 'updated', $request->user());
        app(AuditService::class)->log('user.updated', $request->user()->id, ['email' => $user->email, 'role' => $user->role], 'User updated', User::class, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User updated successfully',
            'data' => $user->fresh()->makeHidden(['password']),
        ]);
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot delete your own account',
            ], 422);
        }

        // The super owner account is the platform's root — only the super owner
        // itself may delete another super owner, and never the last one.
        if ($user->isSuperOwner()) {
            if (! $request->user()->isSuperOwner()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the super owner can delete another super owner.',
                ], 403);
            }
            $superOwnerCount = User::where('role', 'super_owner')->where('status', 'active')->count();
            if ($superOwnerCount <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete the last super owner.',
                ], 422);
            }
        }

        if ($user->isAdmin()) {
            $adminCount = User::whereIn('role', ['admin', 'super_owner'])->where('status', 'active')->count();
            if ($adminCount <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete the last active admin',
                ], 422);
            }
        }

        $user->delete();
        app(AuditService::class)->log('user.deleted', $request->user()->id, ['email' => $user->email], 'User deleted', User::class, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully',
        ]);
    }

    /**
     * Bulk user actions (admin only). Scoped to the active business type.
     * Supported actions: activate, deactivate.
     *
     * Bulk DELETE is intentionally NOT offered: user deletion has role-hierarchy
     * safeguards (last admin/super owner, self-delete) that a bulk endpoint must
     * not bypass. Use the per-row delete for those cases.
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, User::query(), [
            'activate' => fn (Collection $rows) => $rows->each->update(['status' => 'active'])->count(),
            'deactivate' => fn (Collection $rows) => $rows->each->update(['status' => 'inactive'])->count(),
        ], 'users');
    }
}
