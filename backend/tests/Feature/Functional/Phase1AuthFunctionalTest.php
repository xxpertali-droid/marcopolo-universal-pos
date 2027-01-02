<?php

namespace Tests\Feature\Functional;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 1 — Authentication & access control (features 1–4).
 *
 * Complements AuthTest / SecurityTest / PasswordRecoveryTest with the
 * dimensions they do not cover: validation boundaries, inactive accounts,
 * token revocation on logout, invalid bearer tokens and role boundaries.
 */
class Phase1AuthFunctionalTest extends FunctionalTestCase
{
    public function test_login_requires_login_and_password(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['login', 'password']);
    }

    public function test_register_requires_valid_fields(): void
    {
        $this->postJson('/api/v1/auth/register', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'phone', 'password']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Bad Email',
            'email' => 'not-an-email',
            'phone' => '123',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'phone', 'password']);
    }

    public function test_inactive_account_cannot_login(): void
    {
        $user = $this->makeUser('cashier', ['status' => 'inactive']);

        $this->postJson('/api/v1/auth/login', [
            'login' => $user->email,
            'password' => 'password123',
        ])->assertStatus(403)->assertJson(['success' => false]);
    }

    public function test_login_with_unknown_phone_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'login' => '+19999999999',
            'password' => 'password123',
        ])->assertStatus(401)->assertJson(['success' => false]);
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = $this->makeUser('cashier');
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(200);
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertStatus(200);
        $this->assertSame(0, $user->tokens()->count(), 'logout must revoke the personal access token');

        // The sanctum guard caches the resolved user within one test process;
        // drop it so the next request re-authenticates from the (deleted) token.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_invalid_bearer_token_is_rejected(): void
    {
        $this->withToken('definitely-not-a-real-token')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_registration_persists_the_user_and_token_works(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Shopper',
            'email' => 'shopper-'.substr(md5(uniqid('', true)), 0, 8).'@example.com',
            'phone' => $this->uniquePhone(),
            'password' => 'Shopper123',
            'password_confirmation' => 'Shopper123',
        ]);

        $res->assertStatus(201);
        $email = $res->json('data.user.email');
        $token = $res->json('data.token');

        $this->assertDatabaseHas('users', ['email' => $email, 'role' => 'customer', 'status' => 'active']);
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.user.email', $email);
    }

    public function test_customer_role_cannot_reach_pos_business_routes(): void
    {
        $this->asCustomer();

        $this->getJson('/api/v1/products')->assertStatus(403);
        $this->getJson('/api/v1/orders')->assertStatus(403);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => 1, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(403);
    }

    public function test_cashier_cannot_reach_admin_only_routes(): void
    {
        $this->asCashier();

        $this->postJson('/api/v1/products', [
            'name' => 'Blocked',
            'category_id' => 1,
            'selling_price' => 5,
        ])->assertStatus(403);
        $this->postJson('/api/v1/purchases', [])->assertStatus(403);
        $this->getJson('/api/v1/reports/profit-loss')->assertStatus(403);
        $this->putJson('/api/v1/settings', ['business_name' => 'Nope'])->assertStatus(403);
    }

    public function test_password_change_requires_current_password_and_meets_policy(): void
    {
        $user = $this->makeUser('cashier');
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-current',
            'password' => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ])->assertStatus(422);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password123',
            'password' => 'weakpass',
            'password_confirmation' => 'weakpass',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password123',
            'password' => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ])->assertStatus(200);

        $this->assertTrue(Hash::check('NewPass123', User::find($user->id)->password));
    }
}
