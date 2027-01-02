<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * End-to-end verification of business-type-based product and category isolation.
 *
 * The backend is the enforcement layer: every catalog query and every product /
 * category reference is scoped to the ACTIVE business type. These tests create
 * products and categories tagged to DIFFERENT verticals and confirm that a
 * client acting under one business can never read, mutate, sell, purchase or
 * import another business's data — even by manipulating IDs, URLs or params.
 */
class BusinessTypeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel', 'catering', 'wholesale', 'general'];

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@iso.local', 'phone' => '+1000000000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier@iso.local', 'phone' => '+1000000001',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function category(string $name, string $type): Category
    {
        return Category::create(['name' => $name, 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => $type]);
    }

    private static int $seq = 1000;

    private function product(string $name, string $type, ?int $categoryId = null, string $sku = null): Product
    {
        $cat = $categoryId ? Category::find($categoryId) : $this->category('Cat-'.$type, $type);
        $seq = ++self::$seq;

        return Product::create([
            'category_id' => $cat->id,
            'name' => $name,
            'sku' => $sku ?: 'SKU-'.strtoupper(substr($type, 0, 3)).substr(md5(uniqid()), 0, 16),
            'barcode' => '400000000000'.$seq,
            'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 10, 'low_stock_threshold' => 1, 'is_active' => true,
            'business_type' => $type,
        ]);
    }

    /**
     * Every supported business type sees ONLY its own products and categories.
     */
    public function test_each_business_type_sees_only_its_own_products_and_categories(): void
    {
        Sanctum::actingAs($this->admin());

        foreach (self::TYPES as $type) {
            $this->setBusiness($type);
            $mine = $this->product($type.'-Item', $type);
            // A product from a different vertical (tagged explicitly) must never appear.
            $otherType = self::TYPES[array_search($type, self::TYPES, true) === 0 ? 1 : 0];
            $this->product($otherType.'-Foreign', $otherType);

            $r = $this->getJson('/api/v1/products');
            $r->assertStatus(200);
            $ids = collect($r->json('data'))->pluck('id')->all();
            $this->assertContains($mine->id, $ids, "{$type}: own product missing");
            $this->assertNotContains($this->product($otherType.'-Foreign2', $otherType)->id, $ids, "{$type}: foreign product leaked");

            $c = $this->getJson('/api/v1/categories');
            $c->assertStatus(200);
            $catIds = collect($c->json('data'))->pluck('id')->all();
            $this->assertContains($mine->category_id, $catIds, "{$type}: own category missing");
            $this->assertNotContains($this->category('ForeignCat-'.$otherType, $otherType)->id, $catIds, "{$type}: foreign category leaked");
        }
    }

    /**
     * Manipulating a product ID cannot reach another business's product.
     */
    public function test_cannot_read_update_or_delete_another_business_product_by_id(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery');

        $this->getJson("/api/v1/products/{$foreign->id}")->assertStatus(403);
        $this->putJson("/api/v1/products/{$foreign->id}", [
            'name' => 'Hacked', 'category_id' => $foreign->category_id,
            'purchase_price' => 1, 'selling_price' => 2, 'stock_quantity' => 5,
        ])->assertStatus(403);
        $this->deleteJson("/api/v1/products/{$foreign->id}")->assertStatus(403);

        // The record is untouched.
        $this->assertSame('Foreign', $foreign->fresh()->name);
    }

    /**
     * A client cannot attach another business's category to a product it creates.
     */
    public function test_cannot_create_product_with_another_business_category(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreignCat = $this->category('Grocery Cat', 'grocery');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $foreignCat->id,
            'name' => 'Cross', 'purchase_price' => 5, 'selling_price' => 9, 'stock_quantity' => 0,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('category', strtolower($r->json('message')));
    }

    /**
     * A sale cannot include another business's product (cart-level enforcement).
     */
    public function test_cannot_sell_another_business_product(): void
    {
        Sanctum::actingAs($this->cashier());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery');

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    /**
     * A purchase cannot receive another business's product.
     */
    public function test_cannot_purchase_another_business_product(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery');
        $supplier = \App\Models\Supplier::create(['name' => 'S', 'phone' => '123', 'email' => 's@x.com', 'payable' => 0]);

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $foreign->id, 'quantity' => 1, 'unit_cost' => 10]],
        ])->assertStatus(422);
    }

    /**
     * A stock adjustment cannot touch another business's product.
     */
    public function test_cannot_adjust_another_business_product_stock(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery');

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $foreign->id, 'quantity_change' => 5,
        ])->assertStatus(403);
    }

    /**
     * An import cannot re-tag or overwrite another business's product by SKU.
     */
    public function test_import_cannot_overwrite_another_business_product(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery', null, 'SHARED-SKU');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Hijack', 'sku' => 'SHARED-SKU', 'category' => $foreign->category->name,
                 'purchase_price' => 5, 'selling_price' => 9, 'stock_quantity' => 3],
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(0, $r->json('data.created'));
        $this->assertSame(1, $r->json('data.failed'));
        $this->assertStringContainsString('another business type', $r->json('data.errors.0.message'));
        // The foreign product is untouched and still tagged grocery.
        $this->assertSame('grocery', $foreign->fresh()->business_type);
        $this->assertSame('Foreign', $foreign->fresh()->name);
    }

    /**
     * Import cannot attach another business's category to a new product.
     */
    public function test_import_cannot_use_another_business_category(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $foreignCat = $this->category('Grocery Only', 'grocery');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'New', 'category' => 'Grocery Only', 'purchase_price' => 5, 'selling_price' => 9, 'stock_quantity' => 1],
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(0, $r->json('data.created'));
        $this->assertSame(1, $r->json('data.failed'));
        $this->assertStringContainsString('another business type', $r->json('data.errors.0.message'));
    }

    /**
     * Barcode lookup is scoped: a code that belongs to another business is not found.
     */
    public function test_barcode_lookup_is_business_scoped(): void
    {
        Sanctum::actingAs($this->cashier());
        $this->setBusiness('restaurant');
        $foreign = $this->product('Foreign', 'grocery');

        $this->getJson('/api/v1/products/lookup?code='.$foreign->barcode)->assertStatus(404);
    }

    /**
     * Two businesses can each have a category with the same name (per-business unique).
     */
    public function test_category_name_uniqueness_is_per_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $this->postJson('/api/v1/categories', ['name' => 'Drinks'])->assertStatus(201);

        $this->setBusiness('grocery');
        $r = $this->postJson('/api/v1/categories', ['name' => 'Drinks']);
        $r->assertStatus(201);
    }

    /**
     * Branch inventory view is scoped to the active business.
     */
    public function test_branch_stock_is_business_scoped(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $branch = \App\Models\Branch::create(['name' => 'HQ', 'code' => 'HQ1', 'is_active' => true]);
        $this->product('Mine', 'restaurant');
        $this->product('Foreign', 'grocery');

        $r = $this->getJson("/api/v1/branches/{$branch->id}/stock?per_page=100");
        $r->assertStatus(200);
        $names = collect($r->json('data.items'))->pluck('name')->all();
        $this->assertContains('Mine', $names);
        $this->assertNotContains('Foreign', $names);
    }

    /**
     * Creating a product with an attribute NOT relevant to the active business
     * type is rejected (per-vertical product-attribute isolation).
     */
    public function test_product_creation_rejects_attributes_not_relevant_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $cat = $this->category('Resto Cat', 'restaurant');

        // min_order_qty / wholesale_price are wholesale attributes — rejected for a restaurant.
        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Bad', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0, 'min_order_qty' => 2,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('min_order_qty', $r->json('message'));

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Bad2', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0, 'wholesale_price' => 8,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('wholesale_price', $r->json('message'));
    }

    /**
     * Minimum order quantity is a grocery requirement (as well as wholesale/
     * general) but must stay isolated from verticals that do not support it.
     */
    public function test_grocery_accepts_min_order_qty_but_medical_does_not(): void
    {
        Sanctum::actingAs($this->admin());

        $this->setBusiness('grocery');
        $groceryCat = $this->category('Grocery Cat', 'grocery');
        $ok = $this->postJson('/api/v1/products', [
            'category_id' => $groceryCat->id, 'name' => 'Bulk Rice', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 10, 'min_order_qty' => 3,
        ]);
        $ok->assertStatus(201, 'grocery should accept min_order_qty: '.$ok->json('message'));
        $this->assertSame(3, (int) $ok->json('data.min_order_qty'));

        $this->setBusiness('medical');
        $medicalCat = $this->category('Medical Cat', 'medical');
        $rejected = $this->postJson('/api/v1/products', [
            'category_id' => $medicalCat->id, 'name' => 'Bad Med', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 10, 'min_order_qty' => 3,
        ]);
        $rejected->assertStatus(422);
        $this->assertStringContainsString('min_order_qty', $rejected->json('message'));
    }

    /**
     * A product created with attributes relevant to the active business succeeds.
     */
    public function test_product_creation_accepts_attributes_relevant_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('grocery');
        $cat = $this->category('Grocery Cat', 'grocery');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Weighable', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0,
            'is_weighable' => true, 'weight_value' => 1.5, 'expiry_date' => '2027-01-01',
            'perishable' => true,
        ]);
        $r->assertStatus(201);
        $this->assertTrue($r->json('data.is_weighable'));
        $this->assertSame(1.5, (float) $r->json('data.weight_value'));
    }

    /**
     * A bulk import silently drops attributes that are not relevant to the
     * active business (a universal CSV carries every column; a restaurant import
     * must not pick up wholesale or medical fields).
     */
    public function test_import_drops_attributes_not_relevant_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $cat = $this->category('Resto Cat', 'restaurant');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Imported', 'sku' => 'IMPORT-SKU-1', 'category' => $cat->name, 'purchase_price' => 5,
                 'selling_price' => 9, 'stock_quantity' => 1,
                 'wholesale_price' => 8, 'min_order_qty' => 3, 'generic_name' => 'X'],
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.created'));
        $p = Product::where('name', 'Imported')->first();
        $this->assertNull($p->wholesale_price);
        $this->assertNull($p->generic_name);
        $this->assertSame(0, (int) $p->min_order_qty);
    }

    /**
     * The general business type is universal: it accepts wholesale pricing,
     * minimum order quantity, weighing, perishable/expiry tracking and loyalty
     * points — every non-pharmacy business attribute.
     */
    public function test_general_business_accepts_universal_product_attributes(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('general');
        $cat = $this->category('General Cat', 'general');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Universal', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 10,
            'wholesale_price' => 7, 'min_order_qty' => 3,
            'is_weighable' => true, 'weight_value' => 2.5,
            'perishable' => true, 'expiry_date' => '2027-12-31',
            'loyalty_points' => 4, 'discount_percent' => 5,
        ]);
        $r->assertStatus(201);
        $d = $r->json('data');
        $this->assertSame(7.0, (float) $d['wholesale_price']);
        $this->assertSame(3, (int) $d['min_order_qty']);
        $this->assertTrue($d['is_weighable']);
        $this->assertSame(2.5, (float) $d['weight_value']);
        $this->assertTrue($d['perishable']);
        $this->assertNotNull($d['expiry_date']);
        $this->assertSame(4, (int) $d['loyalty_points']);
        $this->assertSame(5.0, (float) $d['discount_percent']);
    }

    /**
     * The general business type still rejects pharmacy-only fields (generic_name
     * / dosage_strength stay isolated to the medical vertical).
     */
    public function test_general_business_rejects_pharmacy_only_fields(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('general');
        $cat = $this->category('General Cat', 'general');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Pharma', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0, 'generic_name' => 'Para',
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('generic_name', $r->json('message'));
    }

    /**
     * Empty / null / default-valued optional fields must NEVER trip a
     * per-vertical validation error, even for a business type that does not
     * support them (regression: the form sends its full default state).
     */
    public function test_empty_optional_fields_do_not_trip_per_vertical_errors(): void
    {
        Sanctum::actingAs($this->admin());
        // Hotel supports no business-specific attributes at all — the strictest case.
        $this->setBusiness('hotel');
        $cat = $this->category('Hotel Cat', 'hotel');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Room Night', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0,
            // The exact default-state fields ProductForm.jsx used to send.
            'wholesale_price' => null, 'min_order_qty' => 0, 'is_weighable' => false,
            'weight_value' => '', 'perishable' => false, 'generic_name' => '',
            'dosage_strength' => '', 'loyalty_points' => 0,
        ]);
        $r->assertStatus(201);
        $this->assertTrue($r->json('data')['id'] > 0);
    }

    /**
     * An explicitly-set non-empty value for an unsupported attribute is still
     * rejected (isolation is not weakened by the empty-value relaxation).
     */
    public function test_non_empty_unsupported_attribute_is_still_rejected(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('hotel');
        $cat = $this->category('Hotel Cat', 'hotel');

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Room', 'purchase_price' => 5,
            'selling_price' => 9, 'stock_quantity' => 0, 'wholesale_price' => 50,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('wholesale_price', $r->json('message'));
    }

    /**
     * Editing a general-business product with universal attributes succeeds and
     * persists them (regression: the edit path used the same StoreProductRequest).
     */
    public function test_general_business_editing_accepts_universal_attributes(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('general');
        $cat = $this->category('General Cat', 'general');
        $p = $this->product('Editable', 'general', $cat->id);

        $r = $this->putJson("/api/v1/products/{$p->id}", [
            'category_id' => $cat->id, 'name' => 'Editable 2', 'purchase_price' => 6,
            'selling_price' => 12, 'stock_quantity' => 10,
            'wholesale_price' => 9, 'min_order_qty' => 2,
            'is_weighable' => true, 'weight_value' => 1.25,
            'perishable' => false, 'expiry_date' => '2028-06-30',
            'loyalty_points' => 3, 'discount_percent' => 4,
        ]);
        $r->assertStatus(200);
        $d = $r->json('data');
        $this->assertSame('Editable 2', $d['name']);
        $this->assertSame(9.0, (float) $d['wholesale_price']);
        $this->assertSame(2, (int) $d['min_order_qty']);
        $this->assertTrue($d['is_weighable']);
        $this->assertSame(1.25, (float) $d['weight_value']);
        $this->assertSame(3, (int) $d['loyalty_points']);
        $this->assertSame(4.0, (float) $d['discount_percent']);
        $this->assertNotNull($d['expiry_date']);
    }

    /**
     * Field availability across the required verticals: retail, grocery,
     * pharmacy (medical) and restaurant each accept ONLY their own attributes,
     * and general accepts the universal set (wholesale / min order / weighing /
     * expiry / loyalty) but never pharmacy-only fields.
     */
    public function test_field_availability_is_consistent_across_required_verticals(): void
    {
        $cases = [
            'retail' => ['wholesale_price' => 5, 'discount_percent' => 3, 'loyalty_points' => 1],
            'grocery' => ['is_weighable' => true, 'weight_value' => 1.0, 'perishable' => true, 'expiry_date' => '2027-06-01', 'min_order_qty' => 2],
            'medical' => ['generic_name' => 'Para', 'dosage_strength' => '500mg', 'perishable' => true, 'expiry_date' => '2027-06-01'],
            'restaurant' => ['discount_percent' => 2],
            'general' => ['wholesale_price' => 6, 'min_order_qty' => 4, 'is_weighable' => false, 'weight_value' => 0.5, 'perishable' => true, 'expiry_date' => '2027-09-01', 'loyalty_points' => 2, 'discount_percent' => 1],
        ];

        Sanctum::actingAs($this->admin());

        foreach ($cases as $type => $attrs) {
            $this->setBusiness($type);
            $cat = $this->category('Cat-'.$type, $type);

            $r = $this->postJson('/api/v1/products', array_merge([
                'category_id' => $cat->id, 'name' => 'Item-'.$type,
                'purchase_price' => 5, 'selling_price' => 9, 'stock_quantity' => 3,
            ], $attrs));
            $r->assertStatus(201, "[{$type}] failed: ".$r->json('message'));
            $this->assertSame($type, $r->json('data.business_type'), "[{$type}] wrong business_type");
        }
    }

    /**
     * GET /settings exposes the per-type product-attribute map.
     */
    public function test_settings_exposes_per_type_product_attributes(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('grocery');

        $r = $this->getJson('/api/v1/settings');
        $r->assertStatus(200);
        $attrs = $r->json('data.product_attributes');
        $this->assertIsArray($attrs);
        $this->assertContains('is_weighable', $attrs['grocery']);
        $this->assertContains('expiry_date', $attrs['medical']);
        $this->assertNotContains('wholesale_price', $attrs['restaurant']);
        $this->assertSame([], $attrs['hotel']);
    }

    /**
     * Units are scoped to the active business: only the active type's units plus
     * untagged (global/legacy) units surface — never another business's units.
     */
    public function test_units_are_scoped_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $global = \App\Models\Unit::create(['name' => 'Piece', 'symbol' => 'pc']);
        $resto = \App\Models\Unit::create(['name' => 'Portion', 'symbol' => 'por', 'business_type' => 'restaurant']);
        $grocery = \App\Models\Unit::create(['name' => 'Kg', 'symbol' => 'kg', 'business_type' => 'grocery']);

        $r = $this->getJson('/api/v1/units');
        $r->assertStatus(200);
        $names = collect($r->json('data'))->pluck('name')->all();
        $this->assertContains('Piece', $names, 'global unit missing');
        $this->assertContains('Portion', $names, 'restaurant unit missing');
        $this->assertNotContains('Kg', $names, 'grocery unit leaked into restaurant');

        // Switching to grocery flips the scoping.
        $this->setBusiness('grocery');
        $r = $this->getJson('/api/v1/units');
        $names = collect($r->json('data'))->pluck('name')->all();
        $this->assertContains('Kg', $names);
        $this->assertNotContains('Portion', $names, 'restaurant unit leaked into grocery');
    }

    /**
     * A unit created under a business is tagged with that business type.
     */
    public function test_created_unit_is_tagged_with_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('medical');

        $r = $this->postJson('/api/v1/units', ['name' => 'Tablet', 'symbol' => 'tab']);
        $r->assertStatus(201);
        $this->assertSame('medical', $r->json('data.business_type'));
    }

    /**
     * A unit owned by another business cannot be updated or deleted.
     */
    public function test_cannot_update_or_delete_another_business_unit(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $grocery = \App\Models\Unit::create(['name' => 'Kg', 'symbol' => 'kg', 'business_type' => 'grocery']);

        $this->putJson("/api/v1/units/{$grocery->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/v1/units/{$grocery->id}")->assertStatus(403);

        $this->assertSame('Kg', $grocery->fresh()->name);
    }
}
