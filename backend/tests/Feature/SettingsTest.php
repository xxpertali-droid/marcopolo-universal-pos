<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\BusinessType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-test@example.com',
            'phone' => '+10000000001',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function superOwner(): User
    {
        return User::create([
            'name' => 'Super Owner',
            'email' => 'owner-test@example.com',
            'phone' => '+10000000003',
            'password' => 'password',
            'role' => 'super_owner',
            'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier',
            'email' => 'cashier-test@example.com',
            'phone' => '+10000000002',
            'password' => 'password',
            'role' => 'cashier',
            'status' => 'active',
        ]);
    }

    public function test_settings_index_exposes_business_type_and_modules(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/settings');

        $response->assertStatus(200)
            ->assertJsonPath('data.business_type', BusinessType::DEFAULT)
            ->assertJsonStructure([
                'data' => [
                    'business_type',
                    'business_types' => ['retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel', 'catering'],
                    'active_modules' => ['tables', 'kitchen_display', 'delivery'],
                ],
            ])
            // ISOLATED: the default vertical (restaurant) activates ONLY its own
            // modules — tables/kitchen/delivery/deals/KOT — and never hotel rooms,
            // catering events or medical prescriptions.
            ->assertJsonPath('data.active_modules.tables', true)
            ->assertJsonPath('data.active_modules.kitchen_display', true)
            ->assertJsonPath('data.active_modules.delivery', true)
            ->assertJsonPath('data.active_modules.deals', true)
            ->assertJsonPath('data.active_modules.rooms', null)
            ->assertJsonPath('data.active_modules.events', null)
            ->assertJsonPath('data.active_modules.prescriptions', null);
    }

    public function test_super_owner_can_update_business_type_but_admin_cannot(): void
    {
        // Changing the global business type is a system-level operation — only
        // the super owner may do it (server-side enforcement). An admin is
        // rejected even though they reach the settings route.
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/settings', ['business_type' => 'medical'])
            ->assertStatus(403);

        $super = $this->superOwner();
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/settings', ['business_type' => 'medical'])
            ->assertStatus(200);

        $this->assertDatabaseHas('settings', [
            'key' => 'business_type',
            'value' => 'medical',
        ]);

        // The live settings index reflects the change and its module map.
        $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.business_type', 'medical')
            ->assertJsonPath('data.active_modules.batches', true)
            ->assertJsonPath('data.active_modules.expiry_alerts', true);
    }

    public function test_invalid_business_type_is_rejected(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->putJson('/api/v1/settings', ['business_type' => 'spaceship'])
            ->assertStatus(422);
    }

    public function test_cashier_cannot_update_settings(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->putJson('/api/v1/settings', ['business_type' => 'hotel'])
            ->assertStatus(403);
    }

    public function test_admin_can_save_business_settings_and_they_persist(): void
    {
        $admin = User::create([
            'name' => 'Settings Admin',
            'email' => 'admin-save@example.com',
            'phone' => '+10000000041',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/settings', [
                'business_name' => 'Marcopolo Media',
                'business_address' => 'Karachi Pakistan',
                'business_phone' => '03152275905',
                'business_email' => 'abc@gmail.com',
                'currency' => 'PKR',
                'invoice_prefix' => 'INV-',
                'receipt_width' => '58',
                'print_receipt' => true,
                'receipt_footer' => 'Thank you!',
                'tax_rate_percent' => 1.75,
                'currency_symbol' => 'Rs',
                'currency_precision' => 2,
                'currency_thousands_sep' => ',',
                'currency_decimal_sep' => '.',
                'currency_position' => 'before',
                'exchange_rates_auto_update' => true,
                'exchange_rates_interval_hours' => 24,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Persisted to the settings table (task: settings survive a refresh).
        $this->assertDatabaseHas('settings', ['key' => 'business_name', 'value' => 'Marcopolo Media']);
        $this->assertDatabaseHas('settings', ['key' => 'invoice_prefix', 'value' => 'INV-']);
        $this->assertDatabaseHas('settings', ['key' => 'receipt_width', 'value' => '58']);
        $this->assertDatabaseHas('settings', ['key' => 'print_receipt', 'value' => '1']);
        $this->assertDatabaseHas('settings', ['key' => 'tax_rate', 'value' => '0.0175']);

        // A re-fetch (page refresh) returns the saved values.
        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/settings/all')
            ->assertOk()
            ->assertJsonPath('data.business_name', 'Marcopolo Media')
            ->assertJsonPath('data.business_address', 'Karachi Pakistan')
            ->assertJsonPath('data.business_phone', '03152275905')
            ->assertJsonPath('data.business_email', 'abc@gmail.com')
            ->assertJsonPath('data.invoice_prefix', 'INV-')
            ->assertJsonPath('data.receipt_width', '58')
            ->assertJsonPath('data.print_receipt', '1')
            ->assertJsonPath('data.tax_rate', '0.0175')
            // The admin settings endpoint exposes the active vertical's module
            // map + overrides, consistent with GET /settings.
            ->assertJsonStructure(['data' => ['active_modules', 'module_overrides', 'business_flags', 'business_types']]);
    }

    public function test_each_business_type_resolves_and_has_module_map(): void
    {
        foreach (array_keys(BusinessType::all()) as $type) {
            $this->assertTrue(BusinessType::isValid($type));
        }

        // ISOLATED: every vertical activates ONLY its own modules; `general`
        // exposes the general-purpose modules (service orders, recurring
        // invoices, custom fields) on top of the shared base POS.
        $this->assertNotEmpty(BusinessType::modulesFor('retail'));
        $this->assertNotEmpty(BusinessType::modulesFor('restaurant'));
        $this->assertNotEmpty(BusinessType::modulesFor('hotel'));
        $this->assertNotEmpty(BusinessType::modulesFor('general'));
        $this->assertSame(
            ['service_orders' => true, 'recurring_invoices' => true, 'custom_fields' => true],
            BusinessType::modulesFor('general')
        );

        // Cross-vertical exclusion: a restaurant never sees hotel rooms or
        // medical prescriptions; a hotel never sees restaurant tables.
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled('restaurant', 'rooms'));
        $this->assertFalse(BusinessType::moduleEnabled('restaurant', 'prescriptions'));
        $this->assertTrue(BusinessType::moduleEnabled('hotel', 'rooms'));
        $this->assertFalse(BusinessType::moduleEnabled('hotel', 'tables'));

        $this->assertFalse(BusinessType::isValid('nonsense'));
        $this->assertSame(BusinessType::DEFAULT, BusinessType::resolve(null));
        $this->assertSame('hotel', BusinessType::resolve('hotel'));
    }

    /**
     * The general vertical is universal: it exposes every non-pharmacy business
     * product attribute (wholesale pricing, min order qty, weighing,
     * perishable/expiry tracking, loyalty) but never pharmacy-only fields.
     */
    public function test_general_business_exposes_universal_product_attributes(): void
    {
        $attrs = BusinessType::productAttributesFor('general');

        $this->assertContains('wholesale_price', $attrs);
        $this->assertContains('min_order_qty', $attrs);
        $this->assertContains('is_weighable', $attrs);
        $this->assertContains('weight_value', $attrs);
        $this->assertContains('perishable', $attrs);
        $this->assertContains('expiry_date', $attrs);
        $this->assertContains('loyalty_points', $attrs);
        $this->assertContains('discount_percent', $attrs);

        // Pharmacy-only fields stay isolated to the medical vertical.
        $this->assertNotContains('generic_name', $attrs);
        $this->assertNotContains('dosage_strength', $attrs);
    }
}
