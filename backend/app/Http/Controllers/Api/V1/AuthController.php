<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use App\Models\User;

class AuthController extends Controller
{
    public const MAX_LOGIN_ATTEMPTS = 5;
    public const LOGIN_WINDOW_SECONDS = 300; // 5 minutes

    /**
     * Register a new user (customer only)
     */
    public function register(RegisterRequest $request)
    {
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),
            'role' => 'customer', // Public registration always creates customers
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'is_super_owner' => $user->role === 'super_owner',
                    'status' => $user->status,
                    'branch_id' => $user->branch_id,
                    'branch' => $user->branch?->name,
                ],
                'token' => $token,
            ],
        ], 201);
    }

    /**
     * Login user (email or phone) — rate-limited per IP+identifier: after
     * MAX_ATTEMPTS failures within a window the identifier is locked out.
     */
    public function login(LoginRequest $request)
    {
        $audit = app(AuditService::class);
        $field = filter_var($request->login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';

        // Throttle key: IP + attempted login (so one attacker cannot brute-force
        // many accounts from one IP, nor one account from many IPs silently).
        $key = 'login:'.sha1($request->ip().'|'.strtolower($request->login));

        if (RateLimiter::tooManyAttempts($key, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);
            return response()->json([
                'success' => false,
                'message' => "Too many login attempts. Try again in {$seconds} seconds.",
                'retry_after' => $seconds,
            ], 429);
        }

        $user = User::where($field, $request->login)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            RateLimiter::hit($key, self::LOGIN_WINDOW_SECONDS);
            $audit->log('auth.login.failed', $user?->id, ['login' => $request->login], 'Failed login attempt');
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401);
        }

        if ($user->status !== 'active') {
            $audit->log('auth.login.blocked', $user->id, [], 'Login blocked — account inactive');
            return response()->json([
                'success' => false,
                'message' => 'Account is not active',
            ], 403);
        }

        RateLimiter::clear($key);
        $audit->log('auth.login.success', $user->id, [], 'Successful login');

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'is_super_owner' => $user->role === 'super_owner',
                    'status' => $user->status,
                    'branch_id' => $user->branch_id,
                    'branch' => $user->branch?->name,
                    'locale' => $user->locale,
                    'avatar' => $user->avatar,
                    'avatar_url' => $user->avatar_url,
                ],
                'token' => $token,
            ],
        ], 200);
    }

    /**
     * Logout user (revoke token)
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        app(AuditService::class)->log('auth.logout', $request->user()->id, [], 'Logout');

        return response()->json([
            'success' => true,
            'message' => 'Logout successful',
        ], 200);
    }

    /**
     * Get current authenticated user
     */
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'message' => 'User retrieved successfully',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'is_super_owner' => $user->role === 'super_owner',
                    'status' => $user->status,
                    'branch_id' => $user->branch_id,
                    'branch' => $user->branch?->name,
                    'locale' => $user->locale,
                    'avatar' => $user->avatar,
                    'avatar_url' => $user->avatar_url,
                    'created_at' => $user->created_at,
                    'updated_at' => $user->updated_at,
                ],
            ],
        ], 200);
    }

    /**
     * Update the authenticated user's preferences (currently the UI locale).
     */
    public function preferences(Request $request)
    {
        $data = $request->validate([
            'locale' => 'required|in:en,roman-ur,ur',
        ]);

        $request->user()->update(['locale' => $data['locale']]);

        return response()->json([
            'success' => true,
            'message' => 'Preferences updated',
            'data' => ['locale' => $request->user()->locale],
        ], 200);
    }

    /**
     * Update the authenticated user's own profile (name / email / phone).
     * A user may only ever edit themselves — other users are managed by admins.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'phone' => 'nullable|string|max:40|unique:users,phone,'.$user->id,
        ]);

        $user->update([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated',
            'data' => ['user' => $this->presentUser($user->fresh())],
        ], 200);
    }

    /**
     * Change the authenticated user's password (current password required).
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|regex:/[A-Za-z]/|regex:/[0-9]/|confirmed',
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'The current password is incorrect.',
                'errors' => ['current_password' => ['The current password is incorrect.']],
            ], 422);
        }

        $user->update(['password' => Hash::make($data['password'])]);

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully',
        ], 200);
    }

    /**
     * Upload a profile photo for the authenticated user.
     */
    public function uploadAvatar(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'avatar' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        if ($user->avatar) {
            \Storage::disk('public')->delete($user->avatar);
        }

        $path = $data['avatar']->store('avatars', 'public');
        $user->update(['avatar' => $path]);

        return response()->json([
            'success' => true,
            'message' => 'Profile photo updated',
            'data' => ['user' => $this->presentUser($user->fresh())],
        ], 200);
    }

    /**
     * Shared user payload for profile endpoints.
     */
    private function presentUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'is_super_owner' => $user->role === 'super_owner',
            'status' => $user->status,
            'branch_id' => $user->branch_id,
            'branch' => $user->branch?->name,
            'locale' => $user->locale,
            'avatar' => $user->avatar,
            'avatar_url' => $user->avatar_url,
        ];
    }
}
