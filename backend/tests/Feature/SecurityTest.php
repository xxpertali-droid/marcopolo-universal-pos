<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $role = 'admin', string $status = 'active'): User
    {
        return User::create([
            'name' => 'User '.$email,
            'email' => $email,
            'phone' => '+1'.substr(md5($email), 0, 10),
            'password' => 'password',
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function rateKey(string $login): string
    {
        return 'login:'.sha1('127.0.0.1|'.strtolower($login));
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        $email = 'ratelimit-'.uniqid().'@example.com';
        $this->user($email);
        RateLimiter::clear($this->rateKey($email));

        // 5 failed attempts → each 401.
        for ($i = 0; $i < AuthController::MAX_LOGIN_ATTEMPTS; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'wrong-password'])
                ->assertStatus(401);
        }

        // The 6th attempt — even with the CORRECT password — is locked out.
        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'password'])
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['retry_after']);
    }

    public function test_successful_login_clears_the_failure_counter(): void
    {
        $email = 'clearlimit-'.uniqid().'@example.com';
        $this->user($email);
        RateLimiter::clear($this->rateKey($email));

        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'wrong'])->assertStatus(401);

        // Correct password clears the counter.
        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'password'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // The limiter is now clear — more attempts are allowed.
        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'wrong'])->assertStatus(401);
    }

    public function test_login_success_and_failure_are_audited(): void
    {
        $email = 'auditlogin-'.uniqid().'@example.com';
        $this->user($email);
        RateLimiter::clear($this->rateKey($email));

        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'wrong'])->assertStatus(401);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login.failed']);

        $this->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'password'])->assertStatus(200);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login.success']);
    }

    public function test_product_and_user_mutations_are_audited(): void
    {
        $admin = $this->user('admin-audit-'.uniqid().'@example.com');
        RateLimiter::clear($this->rateKey($admin->email));

        $category = Category::create(['name' => 'Audited Cat', 'slug' => 'audited-cat-'.uniqid()]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/products', [
                'name' => 'Audited Product',
                'sku' => 'AUD-'.uniqid(),
                'category_id' => $category->id,
                'purchase_price' => 10,
                'selling_price' => 20,
                'stock_quantity' => 5,
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('audit_logs', ['action' => 'product.created']);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/settings', ['business_name' => 'Audited Biz'])
            ->assertStatus(200);

        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    public function test_audit_log_endpoint_filters_and_paginates(): void
    {
        $admin = $this->user('audit-view-'.uniqid().'@example.com');
        RateLimiter::clear($this->rateKey($admin->email));

        AuditLog::create(['action' => 'product.created', 'user_id' => $admin->id, 'description' => 'Product created']);
        AuditLog::create(['action' => 'auth.login.success', 'user_id' => $admin->id, 'description' => 'Login']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/audit-logs?action=product')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.action', 'product.created');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonStructure(['data' => ['items', 'meta', 'actions']]);
    }

    public function test_audit_log_endpoint_is_admin_only(): void
    {
        $cashier = $this->user('audit-cashier-'.uniqid().'@example.com', 'cashier');
        RateLimiter::clear($this->rateKey($cashier->email));

        // Guest first — actingAs persists for the rest of the test.
        $this->getJson('/api/v1/audit-logs')->assertStatus(401);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/audit-logs')
            ->assertStatus(403);
    }

    public function test_registration_enforces_password_policy(): void
    {
        // Weak: 8 chars but no number.
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Weak Pass', 'email' => 'weak-'.uniqid().'@test.local', 'phone' => '+1000000001',
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        // Weak: letters + number but too short.
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Short Pass', 'email' => 'short-'.uniqid().'@test.local', 'phone' => '+1000000002',
            'password' => 'a1', 'password_confirmation' => 'a1',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        // Strong: ≥8 with a letter and a number.
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Strong Pass', 'email' => 'strong-'.uniqid().'@test.local', 'phone' => '+1000000003',
            'password' => 'str0ngPass', 'password_confirmation' => 'str0ngPass',
        ])->assertStatus(201);
    }

    public function test_password_change_enforces_password_policy(): void
    {
        $user = $this->user('pwchange-'.uniqid().'@example.com', 'cashier');
        RateLimiter::clear($this->rateKey($user->email));

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'password',
                'password' => 'weakpass', 'password_confirmation' => 'weakpass',
            ])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
