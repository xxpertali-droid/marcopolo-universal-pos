<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\BusinessType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The module/feature-flag system is STRICTLY ISOLATED per business type:
 *  - BusinessType::moduleEnabled() is the single isModuleEnabled() check.
 *  - Each vertical enables ONLY its own modules, so a grocery store never sees
 *    restaurant tables, hotel rooms or prescriptions (the `module:` middleware
 *    returns 403), and vice versa.
 *  - An admin can enable an extra module via the stored `module_overrides`
 *    setting (applied on top of the type's own map in activeModules()).
 *  - Unknown types and unknown module keys fail closed (never silently enable).
 */
class ModuleGatingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@mod.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    public function test_module_enabled_check_per_type(): void
    {
        // Each vertical enables ONLY its own modules.
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'tables'));
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'kitchen_display'));
        $this->assertTrue(BusinessType::moduleEnabled('hotel', 'rooms'));
        $this->assertTrue(BusinessType::moduleEnabled('medical', 'prescriptions'));
        $this->assertTrue(BusinessType::moduleEnabled('catering', 'events'));
        $this->assertTrue(BusinessType::moduleEnabled('electronics', 'serials'));
        $this->assertTrue(BusinessType::moduleEnabled('garments', 'variant_matrix'));

        // Isolation: a module from one vertical is NOT enabled for another.
        $this->assertFalse(BusinessType::moduleEnabled('grocery', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled('grocery', 'rooms'));
        $this->assertFalse(BusinessType::moduleEnabled('grocery', 'kitchen_display'));
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'prescriptions'));
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'rooms'));
        $this->assertFalse(BusinessType::moduleEnabled('restaurant', 'events'));
        $this->assertFalse(BusinessType::moduleEnabled('bakery', 'prescriptions'));

        // Unknown module / unknown / null type fail closed (never inherit modules).
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'does_not_exist'));
        $this->assertFalse(BusinessType::moduleEnabled('bogus_type', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled(null, 'tables'));
    }

    public function test_module_middleware_returns_403_when_not_enabled(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Restaurant reaches its own modules (200).
        $this->setBusiness('restaurant');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(200);

        // A grocery store is blocked from restaurant/medical/catering modules.
        $this->setBusiness('grocery');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(403);
        $this->getJson('/api/v1/prescriptions')->assertStatus(403);
        $this->getJson('/api/v1/catering-events')->assertStatus(403);

        // Medical reaches prescriptions but not restaurant tables.
        $this->setBusiness('medical');
        $this->getJson('/api/v1/prescriptions')->assertStatus(200);
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(403);
    }

    public function test_module_middleware_blocks_admin_mutations_across_types(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Grocery cannot create a hotel room (rooms module off) -> 403.
        $this->setBusiness('grocery');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-1', 'type' => 'Standard', 'rate_per_night' => 1000,
        ])->assertStatus(403);

        // Hotel can -> 201.
        $this->setBusiness('hotel');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-2', 'type' => 'Standard', 'rate_per_night' => 1000,
        ])->assertStatus(201);
    }

    public function test_admin_override_enables_extra_module_for_that_type_only(): void
    {
        // Grocery has no tables by default.
        $this->setBusiness('grocery');
        $this->assertFalse(BusinessType::activeModuleEnabled('tables'));

        // Admin enables `tables` for grocery only.
        Setting::set('module_overrides', json_encode(['grocery' => ['tables' => true]]));
        $this->assertTrue(BusinessType::activeModuleEnabled('tables'));

        // The override does not leak to another type.
        $this->setBusiness('medical');
        $this->assertFalse(BusinessType::activeModuleEnabled('tables'));

        // An explicit disable also wins over the type's default.
        Setting::set('business_type', 'restaurant');
        Setting::set('module_overrides', json_encode(['restaurant' => ['tables' => false]]));
        $this->assertFalse(BusinessType::activeModuleEnabled('tables'));
    }

    public function test_unauthenticated_request_is_rejected_before_module_check(): void
    {
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(401);
    }

    public function test_new_types_appear_in_settings_payload(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->setBusiness('electronics');
        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.business_type', 'electronics')
            ->assertJsonPath('data.active_modules.serials', true)
            ->assertJsonPath('data.active_modules.rooms', null)
            ->assertJsonPath('data.business_types.electronics', 'Electronics')
            ->assertJsonPath('data.business_types.garments', 'Garments / Clothing');
    }

    public function test_settings_payload_exposes_the_authoritative_module_catalog(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->setBusiness('grocery');

        $res = $this->getJson('/api/v1/settings')->assertOk();
        // The full per-vertical map (every registered type), so the wizard /
        // selector / activation UI always agree with the backend.
        $this->assertSame(BusinessType::modules(), $res->json('data.module_catalog'));
        $this->assertTrue($res->json('data.module_catalog.grocery.batches'));
        $this->assertTrue($res->json('data.module_catalog.restaurant.wastage'));
        $this->assertArrayNotHasKey('prescriptions', $res->json('data.module_catalog.grocery'));
    }

    public function test_unknown_module_override_key_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->setBusiness('retail');

        $this->putJson('/api/v1/settings', ['module_overrides' => ['bogus_module' => true]])
            ->assertStatus(422);
        $this->assertDatabaseMissing('settings', ['key' => 'module_overrides']);
    }

    public function test_module_override_merge_preserves_other_overrides(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->setBusiness('retail');

        // Toggle one module on, then a second — both must persist for retail.
        $this->putJson('/api/v1/settings', ['module_overrides' => ['wastage' => true]])->assertOk();
        $this->putJson('/api/v1/settings', ['module_overrides' => ['variants' => false]])->assertOk();

        $overrides = json_decode((string) Setting::value('module_overrides', '{}'), true);
        $this->assertTrue((bool) $overrides['retail']['wastage']);
        $this->assertFalse((bool) $overrides['retail']['variants']);
        // Other verticals are untouched.
        $this->assertArrayNotHasKey('grocery', $overrides);
    }

    public function test_advance_endpoint_is_gated_by_the_advance_orders_module(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->setBusiness('catering');
        // Default catering enables advance_orders — an admin can disable it.
        Setting::set('module_overrides', json_encode(['catering' => ['advance_orders' => false]]));
        $this->assertFalse(BusinessType::activeModuleEnabled('advance_orders'));

        // Creating an event still works; recording an advance is blocked.
        $event = $this->postJson('/api/v1/catering-events', [
            'title' => 'Wedding', 'client_name' => 'A', 'event_date' => now()->addDays(5)->toDateString(),
            'total' => 1000,
        ])->assertStatus(201)->json('data');

        $this->postJson("/api/v1/catering-events/{$event['id']}/advance", ['amount' => 100])
            ->assertStatus(403);
    }

    public function test_menu_templates_endpoint_is_gated_by_the_bulk_menus_module(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->setBusiness('catering');

        // Enabled by default for catering.
        $this->getJson('/api/v1/catering-menu-templates')->assertOk();

        // Disabled via override → 403.
        Setting::set('module_overrides', json_encode(['catering' => ['bulk_menus' => false]]));
        $this->getJson('/api/v1/catering-menu-templates')->assertStatus(403);
    }
}
