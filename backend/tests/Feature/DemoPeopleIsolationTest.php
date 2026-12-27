<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression: demo customers / suppliers / expenses were created WITHOUT a
 * business_type, and Setting::activeBusinessScope() treats untagged rows as
 * belonging to every business — so the Grocery Customers page listed the
 * restaurant's, medical's and every other vertical's customers at once.
 *
 * The fix has two halves:
 *  1. the demo seeder now tags the rows it creates, and
 *  2. a migration backfills the already-created demo rows from the owning
 *     vertical recorded in their email.
 */
class DemoPeopleIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-'.substr(md5(uniqid('', true)), 0, 16).'@iso.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    /** Create an untagged row exactly as the old seeder did. */
    private function legacyCustomer(string $type, int $n): Customer
    {
        return Customer::create([
            'name' => "Legacy {$type} {$n}",
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => "customer{$n}-{$type}@demo.marcopolo.test",
            'business_type' => null,
        ]);
    }

    private function legacySupplier(string $type, int $n): Supplier
    {
        return Supplier::create([
            'name' => "Legacy Supplier {$type} {$n}",
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => "supplier{$n}-{$type}@demo.marcopolo.test",
            'business_type' => null,
        ]);
    }

    public function test_backfill_derives_each_demo_rows_owning_business(): void
    {
        $grocery = $this->legacyCustomer('grocery', 1);
        $medical = $this->legacyCustomer('medical', 2);
        $catering = $this->legacyCustomer('catering', 3);
        $gSupplier = $this->legacySupplier('grocery', 1);
        $phSupplier = $this->legacySupplier('medical', 2);

        // Re-run the backfill migration's logic (idempotent, NULL-only).
        (require database_path('migrations/2026_12_27_000001_backfill_demo_people_business_type.php'))->up();

        $this->assertSame('grocery', $grocery->fresh()->business_type);
        $this->assertSame('medical', $medical->fresh()->business_type);
        $this->assertSame('catering', $catering->fresh()->business_type);
        $this->assertSame('grocery', $gSupplier->fresh()->business_type);
        $this->assertSame('medical', $phSupplier->fresh()->business_type);
    }

    public function test_backfill_leaves_real_untagged_rows_shared(): void
    {
        $real = Customer::create([
            'name' => 'Walk-in Real',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => 'walkin@shop.example',
            'business_type' => null,
        ]);

        (require database_path('migrations/2026_12_27_000001_backfill_demo_people_business_type.php'))->up();

        // Not part of the demo convention → keeps the documented shared behaviour.
        $this->assertNull($real->fresh()->business_type);
    }

    public function test_grocery_customer_list_excludes_other_verticals_after_backfill(): void
    {
        $grocery = $this->legacyCustomer('grocery', 1);
        $medical = $this->legacyCustomer('medical', 2);
        $catering = $this->legacyCustomer('catering', 3);
        (require database_path('migrations/2026_12_27_000001_backfill_demo_people_business_type.php'))->up();

        Sanctum::actingAs($this->admin());
        Setting::set('business_type', 'grocery');

        $ids = collect($this->getJson('/api/v1/customers?per_page=100')->assertOk()->json('data.items'))->pluck('id')->all();

        $this->assertContains($grocery->id, $ids);
        $this->assertNotContains($medical->id, $ids, 'a medical customer must not appear in the grocery list');
        $this->assertNotContains($catering->id, $ids, 'a catering customer must not appear in the grocery list');
    }

    public function test_grocery_supplier_list_excludes_other_verticals_after_backfill(): void
    {
        $g = $this->legacySupplier('grocery', 1);
        $m = $this->legacySupplier('medical', 2);
        (require database_path('migrations/2026_12_27_000001_backfill_demo_people_business_type.php'))->up();

        Sanctum::actingAs($this->admin());
        Setting::set('business_type', 'grocery');

        $ids = collect($this->getJson('/api/v1/suppliers?per_page=100')->assertOk()->json('data.items'))->pluck('id')->all();

        $this->assertContains($g->id, $ids);
        $this->assertNotContains($m->id, $ids, 'a medical supplier must not appear in the grocery list');
    }
}
