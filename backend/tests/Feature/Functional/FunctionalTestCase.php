<?php

namespace Tests\Feature\Functional;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Shared fixtures for the phase-based functional test matrix.
 *
 * Every test goes through the real HTTP stack (Laravel test client) against
 * the isolated test database, so API integration, validation, permissions and
 * persistence are all exercised for real.
 */
abstract class FunctionalTestCase extends TestCase
{
    use RefreshDatabase;

    protected function uniquePhone(): string
    {
        return '+1'.substr(md5(uniqid('', true)), 0, 14);
    }

    protected function makeUser(string $role = 'admin', array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role).' Functional',
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 12).'@functional.local',
            'phone' => $this->uniquePhone(),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ], $overrides));
    }

    protected function asAdmin(): User
    {
        $user = $this->makeUser('admin');
        Sanctum::actingAs($user);

        return $user;
    }

    protected function asCashier(): User
    {
        $user = $this->makeUser('cashier');
        Sanctum::actingAs($user);

        return $user;
    }

    protected function asCustomer(): User
    {
        $user = $this->makeUser('customer');
        Sanctum::actingAs($user);

        return $user;
    }

    protected function makeCategory(array $overrides = []): Category
    {
        return Category::create(array_merge([
            'name' => 'Functional Cat '.substr(md5(uniqid('', true)), 0, 6),
            'slug' => 'functional-cat-'.substr(md5(uniqid('', true)), 0, 10),
            'business_type' => Setting::activeBusinessType(),
        ], $overrides));
    }

    protected function makeProduct(array $overrides = []): Product
    {
        $categoryId = $overrides['category_id'] ?? null;
        $cat = $categoryId ? Category::find($categoryId) : null;
        if (! $cat) {
            $cat = $this->makeCategory();
        }
        unset($overrides['category_id']);

        return Product::create(array_merge([
            'category_id' => $cat->id,
            'name' => 'Functional Item',
            'sku' => 'FN-'.strtoupper(substr(md5(uniqid('', true)), 0, 10)),
            'barcode' => '4'.substr(preg_replace('/\D/', '', (string) (microtime(true) * 10000)), -11).rand(10, 99),
            'selling_price' => 100,
            'purchase_price' => 60,
            'stock_quantity' => 20,
            'low_stock_threshold' => 5,
            'is_active' => true,
            'business_type' => Setting::activeBusinessType(),
        ], $overrides));
    }

    protected function makeSupplier(array $overrides = []): Supplier
    {
        return Supplier::create(array_merge([
            'name' => 'Functional Supplier '.substr(md5(uniqid('', true)), 0, 6),
            'phone' => $this->uniquePhone(),
            'business_type' => Setting::activeBusinessType(),
        ], $overrides));
    }

    protected function makeCustomer(array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Functional Customer '.substr(md5(uniqid('', true)), 0, 6),
            'phone' => $this->uniquePhone(),
            'business_type' => Setting::activeBusinessType(),
        ], $overrides));
    }

    protected function makeBranch(string $name = null): Branch
    {
        return Branch::create([
            'name' => $name ?? 'Functional Branch '.substr(md5(uniqid('', true)), 0, 6),
            'code' => strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'is_active' => true,
        ]);
    }
}
