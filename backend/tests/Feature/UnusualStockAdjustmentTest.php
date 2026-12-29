<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Unusual stock adjustment alerts: a manual adjustment that moves a very large
 * amount (or wipes the product out) raises a high-priority admin notification;
 * ordinary adjustments do not.
 */
class UnusualStockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@usa.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock = 100): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item '.substr(md5(uniqid('', true)), 0, 6), 'sku' => 'IT-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => 'retail',
        ]);
    }

    public function test_large_manual_adjustment_alerts_admins(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $product = $this->product(100);

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -80,
            'reason' => 'Damaged in storage',
        ])->assertStatus(201);

        $n = UserNotification::where('user_id', $admin->id)
            ->where('title', 'Unusual stock adjustment')
            ->first();
        $this->assertNotNull($n);
        $this->assertSame('high', $n->priority);
        $this->assertEquals(-80.0, (float) $n->data['change']);
    }

    public function test_small_manual_adjustment_does_not_alert(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $product = $this->product(100);

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -2,
            'reason' => 'Breakage',
        ])->assertStatus(201);

        $this->assertSame(0, UserNotification::where('user_id', $admin->id)
            ->where('title', 'Unusual stock adjustment')->count());
    }

    public function test_wiping_out_a_product_raises_an_alert(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        // 12 units: below the 50-unit threshold but wiping it out from >= 10.
        $product = $this->product(12);

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -12,
            'reason' => 'Lost',
        ])->assertStatus(201);

        $this->assertSame(1, UserNotification::where('user_id', $admin->id)
            ->where('title', 'Unusual stock adjustment')->count());
    }
}
