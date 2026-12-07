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
 * The module/feature-flag system (Step 3):
 *  - BusinessType::moduleEnabled() is the single isModuleEnabled() check.
 *  - The `module:` middleware blocks a vertical route (403) when the feature is
 *    not enabled for the CURRENTLY ACTIVE business type, and lets it through
 *    (200) when it is.
 *  - The two newly added verticals (electronics, garments) resolve and enable
 *    their own module maps.
 */
class ModuleGatingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.rand(1000, 9999).'@mod.local',
            'phone' => '+1000'.rand(100000, 999999),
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
        // New verticals carry their own module maps.
        $this->assertTrue(BusinessType::isValid('electronics'));
        $this->assertTrue(BusinessType::isValid('garments'));
        $this->assertTrue(BusinessType::moduleEnabled('electronics', 'serials'));
        $this->assertTrue(BusinessType::moduleEnabled('electronics', 'variants'));
        $this->assertTrue(BusinessType::moduleEnabled('garments', 'variants'));
        $this->assertTrue(BusinessType::moduleEnabled('garments', 'barcode'));

        // Existing verticals keep their maps.
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled('grocery', 'tables'));
        $this->assertTrue(BusinessType::moduleEnabled('medical', 'prescriptions'));
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'prescriptions'));

        // Unknown module / unknown / null type fail closed (never inherit modules).
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'does_not_exist'));
        $this->assertFalse(BusinessType::moduleEnabled('bogus_type', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled(null, 'tables'));
    }

    public function test_module_middleware_blocks_disabled_route(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // A grocery store does not enable restaurant tables → 403.
        $this->setBusiness('grocery');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(403);

        // A restaurant enables tables → 200.
        $this->setBusiness('restaurant');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(200);

        // Medical prescriptions are blocked for a bakery, allowed for medical.
        $this->setBusiness('bakery');
        $this->getJson('/api/v1/prescriptions')->assertStatus(403);
        $this->setBusiness('medical');
        $this->getJson('/api/v1/prescriptions')->assertStatus(200);
    }

    public function test_module_middleware_covers_admin_mutations(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Hotel rooms are an admin-only mutation; blocked unless hotel is active.
        $this->setBusiness('grocery');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-1', 'type' => 'Standard', 'rate_per_night' => 1000,
        ])->assertStatus(403);

        $this->setBusiness('hotel');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-1', 'type' => 'Standard', 'rate_per_night' => 1000,
        ])->assertStatus(201);
    }

    public function test_unauthenticated_request_is_rejected_before_module_check(): void
    {
        // No bearer token → 401 (auth runs before the module gate).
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
            ->assertJsonPath('data.business_types.electronics', 'Electronics')
            ->assertJsonPath('data.business_types.garments', 'Garments / Clothing');
    }
}
