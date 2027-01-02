<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Predictive low-stock signals (GET /api/v1/inventory/forecast).
 *
 * The forecast is a pure aggregation over sales history the app already writes
 * (paid pos_orders + pos_order_items) — no new tables, no schema change. These
 * tests create real orders at controlled dates and assert the projected
 * days-of-cover / reorder recommendation is correct, and that a product with no
 * sales history is never falsely flagged.
 */
class StockForecastTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-fc-'.substr(md5(uniqid('', true)), 0, 8).'@test.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 15),
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(string $name, int $stock, int $threshold = 5, string $type = 'general'): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 8), 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 12)])->id,
            'name' => $name, 'sku' => 'SKU-'.substr(md5(uniqid('', true)), 0, 12),
            'selling_price' => 10, 'purchase_price' => 4,
            'stock_quantity' => $stock, 'low_stock_threshold' => $threshold,
            'is_active' => true, 'tracks_stock' => true, 'business_type' => $type,
        ]);
    }

    /** Create a paid order for $qty of $product, dated $daysAgo days in the past. */
    private function sale(User $user, Product $product, int $qty, int $daysAgo): void
    {
        $order = PosOrder::create([
            'order_number' => 'POS-FC'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $user->id, 'subtotal' => $qty * 10, 'tax' => 0, 'total' => $qty * 10,
            'paid_amount' => $qty * 10, 'credit_amount' => 0, 'payment_method' => 'cash',
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => 10, 'quantity' => $qty, 'line_total' => $qty * 10,
        ]);
    }

    public function test_forecast_projects_days_of_cover_from_sales_velocity(): void
    {
        Setting::updateOrCreate(['key' => 'business_type'], ['value' => 'general']);
        $admin = $this->admin();
        $p = $this->product('Fast Mover', stock: 30);
        // 3 units/day over the 30-day window = velocity 3/day -> 30 / 3 = 10 days cover.
        for ($d = 0; $d < 30; $d++) {
            $this->sale($admin, $p, 3, $d);
        }

        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/v1/inventory/forecast?days=30');

        $res->assertOk();
        $row = collect($res->json('data.items'))->firstWhere('product_id', $p->id);
        $this->assertNotNull($row);
        $this->assertEquals(3.0, $row['daily_velocity']);
        $this->assertEquals(10.0, $row['days_of_cover']);
        $this->assertContains($row['risk'], ['watch', 'soon', 'critical']);
    }

    public function test_forecast_flags_products_that_will_run_out_before_reorder(): void
    {
        Setting::updateOrCreate(['key' => 'business_type'], ['value' => 'general']);
        $admin = $this->admin();
        $p = $this->product('About To Go', stock: 4);
        // 2/day -> 4 units covers 2 days; that is below a 7-day lead time.
        for ($d = 0; $d < 10; $d++) {
            $this->sale($admin, $p, 2, $d);
        }

        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/v1/inventory/forecast?days=30&lead_time=7');

        $row = collect($res->json('data.items'))->firstWhere('product_id', $p->id);
        $this->assertNotNull($row);
        $this->assertSame('critical', $row['risk']);
        // Recommended reorder tops stock back up to the reorder point
        // (velocity × (lead + safety)), which here exceeds the current stock.
        $this->assertEquals(3, $row['recommended_order_qty']);
        $this->assertGreaterThan($row['stock_quantity'], $row['reorder_point']);
    }

    public function test_forecast_excludes_products_with_no_sales_history(): void
    {
        Setting::updateOrCreate(['key' => 'business_type'], ['value' => 'general']);
        $admin = $this->admin();
        $this->product('Never Sold', stock: 0); // zero stock but no demand

        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/v1/inventory/forecast');

        $res->assertOk();
        $this->assertCount(0, $res->json('data.items'));
    }

    public function test_forecast_ignores_non_inventory_and_other_business_products(): void
    {
        Setting::updateOrCreate(['key' => 'business_type'], ['value' => 'restaurant']);
        $admin = $this->admin();
        $service = $this->product('Catering Per Head', stock: 0, type: 'restaurant');
        $service->tracks_stock = false; $service->save();
        $otherVertical = $this->product('Grocery Item', stock: 2, type: 'grocery');

        for ($d = 0; $d < 10; $d++) {
            $this->sale($admin, $service, 5, $d);
            $this->sale($admin, $otherVertical, 5, $d);
        }

        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/v1/inventory/forecast');

        $res->assertOk();
        $ids = collect($res->json('data.items'))->pluck('product_id');
        $this->assertFalse($ids->contains($service->id), 'A non-stock service must never be forecast.');
        $this->assertFalse($ids->contains($otherVertical->id), 'Another vertical\'s product must not leak in.');
    }

    public function test_forecast_is_admin_scoped(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-fc-'.substr(md5(uniqid('', true)), 0, 8).'@test.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 15),
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/inventory/forecast')->assertForbidden();
    }
}
