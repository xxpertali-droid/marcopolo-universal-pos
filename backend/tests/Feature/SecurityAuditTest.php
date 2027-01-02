<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\HotelReservation;
use App\Models\HotelRoom;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\QrMenuToken;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Security-audit regression suite (2027-01-01).
 *
 * Covers the remediations from the security audit: public QR menu token gate,
 * wholesale portal brute-force protection, realtime channel staff-only,
 * private guest-ID storage with signed URLs, token revocation on password
 * change, security headers, register throttling and Sanctum token expiry.
 */
class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin'): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-sec-'.substr(md5(uniqid('', true)), 0, 16).'@example.com',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function restaurantToken(): array
    {
        Setting::set('business_type', 'restaurant');

        $table = RestaurantTable::create([
            'name' => 'T'.uniqid(),
            'code' => 'T'.uniqid(),
            'capacity' => 4,
            'status' => 'available',
            'floor' => 'Ground',
            'is_active' => true,
        ]);

        $admin = $this->user('admin');
        $token = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/qr-menu/tokens', ['restaurant_table_id' => $table->id])
            ->assertStatus(201)
            ->json('data.token');

        return [$table, $token, $admin];
    }

    // ---- QR menu ------------------------------------------------------------

    public function test_qr_menu_requires_a_valid_token(): void
    {
        Setting::set('business_type', 'restaurant');

        // No token → refused.
        $this->getJson('/api/v1/qr-menu/menu')->assertStatus(422);
        // Bogus token → refused.
        $this->getJson('/api/v1/qr-menu/menu?token=not-a-real-token')->assertStatus(422);
    }

    public function test_qr_menu_is_refused_outside_the_restaurant_vertical(): void
    {
        [$table, $token] = $this->restaurantToken();

        $category = Category::create(['name' => 'Sec Food '.uniqid(), 'slug' => 'sec-food-'.uniqid()]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Sec Product '.uniqid(),
            'sku' => 'SEC-'.uniqid(),
            'purchase_price' => 10,
            'selling_price' => 20,
            'stock_quantity' => 100,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);

        // Switch the install to another vertical — the old QR token must stop working.
        Setting::set('business_type', 'grocery');

        $this->getJson('/api/v1/qr-menu/menu?token='.$token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('token');
        $this->postJson('/api/v1/qr-menu/orders', [
            'token' => $token,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('token');
    }

    public function test_qr_feedback_rejects_an_order_from_another_table(): void
    {
        [$table, $token, $admin] = $this->restaurantToken();

        $otherTable = RestaurantTable::create([
            'name' => 'T-other-'.uniqid(),
            'code' => 'T-other-'.uniqid(),
            'capacity' => 4,
            'status' => 'available',
            'floor' => 'Ground',
            'is_active' => true,
        ]);

        $otherOrder = PosOrder::create([
            'order_number' => 'QR-OTHER-'.uniqid(),
            'user_id' => $admin->id,
            'business_type' => 'restaurant',
            'order_type' => 'dine_in',
            'restaurant_table_id' => $otherTable->id,
            'status' => 'pending',
            'subtotal' => 0,
            'tax' => 0,
            'discount_amount' => 0,
            'promotion_discount' => 0,
            'loyalty_discount' => 0,
            'total' => 0,
            'paid_amount' => 0,
            'credit_amount' => 0,
            'payment_method' => 'cash',
        ]);

        $this->postJson('/api/v1/qr-menu/feedback', [
            'token' => $token,
            'rating' => 5,
            'pos_order_id' => $otherOrder->id,
        ])->assertStatus(422);
    }

    // ---- Wholesale portal ---------------------------------------------------

    private function portalCustomer(array $attrs = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Portal Customer '.uniqid(),
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => 'portal-'.uniqid().'@local.test',
            'business_type' => 'wholesale',
            'price_level' => 'wholesale',
            'portal_password' => Hash::make('secret-pass-1'),
            'portal_token' => 'tok-'.uniqid(),
        ], $attrs));
    }

    public function test_wholesale_portal_login_is_rate_limited(): void
    {
        Setting::set('business_type', 'wholesale');
        $customer = $this->portalCustomer();

        $key = 'portal-login:'.sha1('127.0.0.1|'.strtolower($customer->email));
        RateLimiter::clear($key);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/wholesale/portal/login', [
                'identifier' => $customer->email,
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        // Sixth attempt — even with the correct password — is locked out.
        $this->postJson('/api/v1/wholesale/portal/login', [
            'identifier' => $customer->email,
            'password' => 'secret-pass-1',
        ])->assertStatus(429);
    }

    public function test_wholesale_portal_login_ignores_other_business_customers(): void
    {
        Setting::set('business_type', 'wholesale');
        $customer = $this->portalCustomer(['business_type' => 'grocery']);

        RateLimiter::clear('portal-login:'.sha1('127.0.0.1|'.strtolower($customer->email)));

        $this->postJson('/api/v1/wholesale/portal/login', [
            'identifier' => $customer->email,
            'password' => 'secret-pass-1',
        ])->assertStatus(422);
    }

    // ---- Realtime -----------------------------------------------------------

    public function test_realtime_authorize_rejects_non_staff_roles(): void
    {
        Setting::set('business_type', 'grocery');

        Sanctum::actingAs($this->user('customer'));
        $this->postJson('/api/v1/realtime/authorize')->assertStatus(403);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/realtime/authorize')->assertOk()->assertJsonPath('data.allowed', true);
    }

    // ---- Hotel guest ID (PII) ----------------------------------------------

    public function test_guest_id_image_is_stored_privately_and_served_only_by_signed_url(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Setting::set('business_type', 'hotel');

        $room = HotelRoom::create([
            'number' => 'R'.uniqid(),
            'floor' => '1',
            'type' => 'double',
            'rate_per_night' => 5000,
            'status' => 'available',
            'is_active' => true,
        ]);

        $admin = $this->user('admin');
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id,
                'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(),
                'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000,
                'advance_paid' => 0,
            ])->assertStatus(201)->json('data.id');

        $upload = UploadedFile::fake()->image('id.jpg', 200, 200);
        $res = $this->actingAs($admin, 'sanctum')
            ->post("/api/v1/hotel-reservations/{$id}/guest/id", ['id_image' => $upload])
            ->assertOk();

        $path = $res->json('data.id_image');
        $url = $res->json('data.url');

        // Stored on the PRIVATE disk, never on the public disk.
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        // The URL is signed and works while valid.
        $this->assertStringContainsString('signature=', (string) $url);
        $this->get($url)->assertOk();

        // The same path without a valid signature is refused.
        $unsigned = explode('?', (string) $url)[0];
        $this->get($unsigned)->assertStatus(403);

        // The reservation payload exposes the signed URL, not a public asset URL.
        $shown = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$id}")
            ->assertOk()
            ->json('data.id_image_url');
        $this->assertStringContainsString('signature=', (string) $shown);
        $this->assertStringNotContainsString('/storage/', (string) $shown);
    }

    // ---- Auth / session -----------------------------------------------------

    public function test_changing_password_revokes_other_tokens(): void
    {
        $user = $this->user('cashier');

        $login = fn () => $this->postJson('/api/v1/auth/login', [
            'login' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('data.token');

        $tokenA = $login();
        $tokenB = $login();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'password',
                'password' => 'newpass123',
                'password_confirmation' => 'newpass123',
            ])->assertOk();

        // The test client reuses the resolved auth guard between requests, so
        // clear it to make each request authenticate with its own bearer token.
        auth()->forgetGuards();

        // The other session's token is dead…
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson('/api/v1/auth/me')->assertStatus(401);

        auth()->forgetGuards();

        // …while the current session stays signed in.
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_register_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/register', [])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/register', [])->assertStatus(429);
    }

    public function test_sanctum_tokens_expire(): void
    {
        $expiration = config('sanctum.expiration');

        $this->assertNotNull($expiration, 'Sanctum tokens must have a finite lifetime.');
        $this->assertGreaterThan(0, (int) $expiration);
    }

    // ---- Headers ------------------------------------------------------------

    public function test_security_headers_are_present(): void
    {
        $response = $this->getJson('/api/v1/settings');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('Content-Security-Policy');
    }
}
