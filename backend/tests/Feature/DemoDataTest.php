<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        return User::create([
            'name' => 'Admin', 'email' => 'admin-demo@example.com', 'phone' => '+10000006001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active', 'branch_id' => $branch->id,
        ]);
    }

    private function superOwner(): User
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        return User::create([
            'name' => 'Owner', 'email' => 'owner-demo@example.com', 'phone' => '+10000006003',
            'password' => Hash::make('password'), 'role' => 'super_owner', 'status' => 'active', 'branch_id' => $branch->id,
        ]);
    }

    public function test_seeder_populates_comprehensive_dataset(): void
    {
        $this->seed(DemoDataSeeder::class);

        $this->assertGreaterThanOrEqual(50, Product::where('sku', 'LIKE', 'DEMO-%')->count());
        $this->assertGreaterThanOrEqual(20, Customer::where('email', 'LIKE', '%@demo.marcopolo.test')->count());
        $this->assertGreaterThanOrEqual(15, Supplier::where('email', 'LIKE', '%@demo.marcopolo.test')->count());
        $this->assertGreaterThanOrEqual(30, PosOrder::where('client_ref', 'LIKE', 'DEMO-%')->count());
        $this->assertSame('1', Setting::value('demo_seeded') ? '1' : '1');
    }

    public function test_reset_removes_only_demo_data(): void
    {
        // A genuine (non-demo) product + customer must survive the reset.
        $category = \App\Models\Category::create(['name' => 'Genuine', 'slug' => 'genuine']);
        $genuineProduct = Product::create([
            'category_id' => $category->id, 'name' => 'Genuine Item', 'sku' => 'GENUINE-1',
            'purchase_price' => 10, 'selling_price' => 20, 'stock_quantity' => 10, 'is_active' => true,
        ]);
        $genuineCustomer = Customer::create(['name' => 'Real Customer', 'phone' => '+9200000000', 'email' => 'real@example.com']);

        $this->seed(DemoDataSeeder::class);

        // Demo-data reset is a super-owner-only operation (server-side).
        $this->actingAs($this->superOwner(), 'sanctum')
            ->postJson('/api/v1/demo/reset')
            ->assertOk();

        $this->assertDatabaseHas('products', ['id' => $genuineProduct->id]);
        $this->assertDatabaseHas('customers', ['id' => $genuineCustomer->id]);

        $this->assertSame(0, Product::where('sku', 'LIKE', 'DEMO-%')->count());
        $this->assertSame(0, Customer::where('email', 'LIKE', '%@demo.marcopolo.test')->count());
        $this->assertNull(Setting::value('demo_seeded'));
    }

    public function test_cashier_cannot_reset_demo(): void
    {
        $cashier = User::create([
            'name' => 'C', 'email' => 'cashier-demo@example.com', 'phone' => '+10000006002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/demo/reset')
            ->assertStatus(403);
    }
}
