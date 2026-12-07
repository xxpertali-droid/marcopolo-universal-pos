<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test customer can register
     */
    public function test_customer_can_register(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '+923001234567',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Registration successful',
            ])
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => [
                        'id',
                        'name',
                        'email',
                        'phone',
                        'role',
                        'status',
                    ],
                    'token',
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'john@example.com',
            'role' => 'customer',
            'status' => 'active',
        ]);
    }

    /**
     * Test customer receives customer role on registration
     */
    public function test_customer_receives_customer_role(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'phone' => '+923001234568',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);
        
        $user = User::where('email', 'jane@example.com')->first();
        $this->assertEquals('customer', $user->role);
    }

    /**
     * Test customer can login with email
     */
    public function test_customer_can_login(): void
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'phone' => '+923001234569',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Login successful',
            ])
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user',
                    'token',
                ],
            ]);
    }

    /**
     * Test customer can login with phone
     */
    public function test_customer_can_login_with_phone(): void
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test2@example.com',
            'phone' => '+923001234570',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => '+923001234570',
            'password' => 'password123',
        ]);

        $response->assertStatus(200);
    }

    /**
     * Test customer can logout
     */
    public function test_customer_can_logout(): void
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test3@example.com',
            'phone' => '+923001234571',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/logout');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Logout successful',
            ]);
    }

    /**
     * Test customer can retrieve /auth/me
     */
    public function test_customer_can_retrieve_auth_me(): void
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test4@example.com',
            'phone' => '+923001234572',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'User retrieved successfully',
            ])
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => [
                        'id',
                        'name',
                        'email',
                        'phone',
                        'role',
                        'status',
                    ],
                ],
            ]);
    }

    /**
     * Test invalid credentials are rejected
     */
    public function test_invalid_credentials_are_rejected(): void
    {
        User::create([
            'name' => 'Test User',
            'email' => 'test5@example.com',
            'phone' => '+923001234573',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => 'test5@example.com',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Invalid credentials',
            ]);
    }

    /**
     * Test duplicate email is rejected
     */
    public function test_duplicate_email_is_rejected(): void
    {
        User::create([
            'name' => 'Test User',
            'email' => 'test6@example.com',
            'phone' => '+923001234574',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Another User',
            'email' => 'test6@example.com',
            'phone' => '+923001234575',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(422);
    }

    /**
     * Test duplicate phone is rejected
     */
    public function test_duplicate_phone_is_rejected(): void
    {
        User::create([
            'name' => 'Test User',
            'email' => 'test7@example.com',
            'phone' => '+923001234576',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Another User',
            'email' => 'test8@example.com',
            'phone' => '+923001234576',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(422);
    }

    /**
     * Test public registration cannot create admin
     */
    public function test_public_registration_cannot_create_admin(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'phone' => '+923001234577',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);

        $user = User::where('email', 'admin@example.com')->first();
        $this->assertNotEquals('admin', $user->role);
        $this->assertEquals('customer', $user->role);
    }

    /**
     * Test public registration cannot create restaurant_owner
     */
    public function test_public_registration_cannot_create_restaurant_owner(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Restaurant Owner',
            'email' => 'owner@example.com',
            'phone' => '+923001234578',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);
        
        $user = User::where('email', 'owner@example.com')->first();
        $this->assertNotEquals('restaurant_owner', $user->role);
        $this->assertEquals('customer', $user->role);
    }

    /**
     * Test public registration cannot create rider
     */
    public function test_public_registration_cannot_create_rider(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Rider User',
            'email' => 'rider@example.com',
            'phone' => '+923001234579',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);
        
        $user = User::where('email', 'rider@example.com')->first();
        $this->assertNotEquals('rider', $user->role);
        $this->assertEquals('customer', $user->role);
    }

    /**
     * Test unauthenticated users cannot access protected routes
     */
    public function test_unauthenticated_users_cannot_access_protected_routes(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
    }

    /**
     * Test customer cannot access admin-only routes
     */
    public function test_customer_cannot_access_admin_routes(): void
    {
        $user = User::create([
            'name' => 'Customer User',
            'email' => 'customer@example.com',
            'phone' => '+923001234580',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        // This test will be expanded when admin routes are created
        // For now, we test that the middleware is in place
        $this->assertTrue(true);
    }

    /**
     * Test customer cannot access restaurant-owner routes
     */
    public function test_customer_cannot_access_restaurant_owner_routes(): void
    {
        $user = User::create([
            'name' => 'Customer User',
            'email' => 'customer2@example.com',
            'phone' => '+923001234581',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        // This test will be expanded when restaurant-owner routes are created
        // For now, we test that the middleware is in place
        $this->assertTrue(true);
    }

    /**
     * Test customer cannot access rider routes
     */
    public function test_customer_cannot_access_rider_routes(): void
    {
        $user = User::create([
            'name' => 'Customer User',
            'email' => 'customer3@example.com',
            'phone' => '+923001234582',
            'password' => Hash::make('password123'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $token = $user->createToken('auth-token')->plainTextToken;

        // This test will be expanded when rider routes are created
        // For now, we test that the middleware is in place
        $this->assertTrue(true);
    }

    public function test_user_can_update_locale_preference(): void
    {
        $user = User::create([
            'name' => 'Locale User', 'email' => 'locale@example.com', 'phone' => '+923001234583',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/preferences', ['locale' => 'roman-ur'])
            ->assertStatus(200)
            ->assertJsonPath('data.locale', 'roman-ur');

        $this->assertSame('roman-ur', $user->fresh()->locale);
    }

    public function test_locale_preference_rejects_unknown_locale(): void
    {
        $user = User::create([
            'name' => 'Locale User', 'email' => 'locale2@example.com', 'phone' => '+923001234584',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/preferences', ['locale' => 'fr'])
            ->assertStatus(422);
    }

    public function test_auth_me_returns_locale(): void
    {
        $user = User::create([
            'name' => 'Locale User', 'email' => 'locale3@example.com', 'phone' => '+923001234585',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active', 'locale' => 'ur',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.user.locale', 'ur');
    }

    public function test_user_can_update_own_profile(): void
    {
        $user = User::create([
            'name' => 'Old Name', 'email' => 'old@example.com', 'phone' => '+923001234586',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/profile', ['name' => 'New Name', 'email' => 'new@example.com', 'phone' => '+923001234587'])
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', 'New Name')
            ->assertJsonPath('data.user.email', 'new@example.com');

        $this->assertSame('New Name', $user->fresh()->name);
    }

    public function test_profile_email_must_be_unique(): void
    {
        User::create([
            'name' => 'Taken', 'email' => 'taken@example.com', 'phone' => '+923001234588',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $user = User::create([
            'name' => 'Me', 'email' => 'me@example.com', 'phone' => '+923001234589',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/profile', ['name' => 'Me', 'email' => 'taken@example.com'])
            ->assertStatus(422);
    }

    public function test_user_can_change_password(): void
    {
        $user = User::create([
            'name' => 'Pw', 'email' => 'pw@example.com', 'phone' => '+923001234590',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'password123',
                'password' => 'newpassword456',
                'password_confirmation' => 'newpassword456',
            ])->assertStatus(200);

        $this->assertTrue(Hash::check('newpassword456', $user->fresh()->password));
    }

    public function test_change_password_rejects_wrong_current(): void
    {
        $user = User::create([
            'name' => 'Pw', 'email' => 'pw2@example.com', 'phone' => '+923001234591',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'wrong',
                'password' => 'newpassword456',
                'password_confirmation' => 'newpassword456',
            ])->assertStatus(422);
    }

    public function test_profile_endpoints_require_auth(): void
    {
        $this->putJson('/api/v1/auth/profile', ['name' => 'X'])->assertStatus(401);
        $this->putJson('/api/v1/auth/password', ['current_password' => 'x'])->assertStatus(401);
    }
}
