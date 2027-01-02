<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Deal;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verifies the duplicate-prevention layer added on 2026-12-17:
 *  1. DB-level unique constraints (suppliers.phone/email, modifier_options
 *     (group,name), recipe_ingredients (recipe,ingredient), product_variants
 *     (product,name), deals (name,business_type), modifier_groups
 *     (name,business_type)).
 *  2. Backend validation that rejects duplicate entry with a clean 422 and
 *     preserves the existing row (concurrent-safe via the DB constraint).
 */
class DuplicatePreventionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'restaurant');
        Setting::set('tax_rate', '0');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Dup Admin',
            'email' => 'dup-admin@test.local',
            'phone' => '+1 555 000 0001',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function product(string $name = 'Dup Product', string $sku = 'DUP-001'): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => $name,
            'sku' => $sku,
            'business_type' => 'restaurant',
            'selling_price' => 100,
            'stock_quantity' => 10,
            'tracks_stock' => true,
        ]);
    }

    public function test_supplier_duplicate_phone_is_rejected(): void
    {
        Supplier::create(['name' => 'Sup One', 'phone' => '+92 300 111 1111']);
        $dup = Supplier::create(['name' => 'Sup Two', 'phone' => '+92 300 222 2222']);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/suppliers', ['name' => 'Sup Three', 'phone' => $dup->phone])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertDatabaseCount('suppliers', 2);
    }

    public function test_supplier_duplicate_email_is_rejected(): void
    {
        Supplier::create(['name' => 'Sup A', 'email' => 'a@test.local']);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/suppliers', ['name' => 'Sup B', 'email' => 'a@test.local'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_supplier_update_ignores_own_phone(): void
    {
        $sup = Supplier::create(['name' => 'Sup C', 'phone' => '+92 300 333 3333']);

        $this->actingAs($this->admin(), 'sanctum')
            ->putJson("/api/v1/suppliers/{$sup->id}", ['name' => 'Sup C Renamed', 'phone' => $sup->phone])
            ->assertOk();
    }

    public function test_modifier_option_duplicate_name_is_rejected(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/modifiers/groups', [
                'name' => 'Group',
                'options' => [
                    ['name' => 'Hot'],
                    ['name' => 'Hot'], // duplicate within payload
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('options.1.name');
    }

    public function test_modifier_group_unique_name_per_business(): void
    {
        ModifierGroup::create(['name' => 'Spice', 'business_type' => 'restaurant']);
        Setting::set('business_type', 'restaurant');

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/modifiers/groups', ['name' => 'Spice'])
            ->assertStatus(422);
    }

    public function test_product_variant_duplicate_name_is_rejected(): void
    {
        $product = $this->product('Burger', 'DUP-BURGER');
        ProductVariant::create(['product_id' => $product->id, 'name' => 'Large', 'stock_quantity' => 0]);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$product->id}/variants", ['name' => 'Large', 'stock_quantity' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_deal_duplicate_name_per_business_is_rejected(): void
    {
        $product = $this->product('Deal Item', 'DUP-DEAL-ITEM');
        Deal::create(['name' => 'Combo', 'price' => 500, 'business_type' => 'restaurant']);
        Setting::set('business_type', 'restaurant');

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/deals', [
                'name' => 'Combo',
                'price' => 500,
                'items' => [['product_id' => $product->id]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }
}
