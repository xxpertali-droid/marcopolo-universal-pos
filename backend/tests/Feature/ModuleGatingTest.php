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
 * The module/feature-flag system:
 *  - BusinessType::moduleEnabled() is the single isModuleEnabled() check.
 *  - The platform is UNIVERSAL: every real module is enabled for every valid
 *    business type, so the `module:` middleware lets every vertical route
 *    through for any business (200), while unknown types and unknown module
 *    keys still fail closed (never silently enable anything).
 *  - The two added verticals (electronics, garments) resolve and enable their
 *    own module maps like every other vertical.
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

        // UNIVERSAL: a module belonging to one vertical is enabled for every
        // valid vertical (every module lives in every business).
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'tables'));
        $this->assertTrue(BusinessType::moduleEnabled('grocery', 'tables'));
        $this->assertTrue(BusinessType::moduleEnabled('medical', 'prescriptions'));
        $this->assertTrue(BusinessType::moduleEnabled('retail', 'prescriptions'));
        $this->assertTrue(BusinessType::moduleEnabled('retail', 'rooms'));
        $this->assertTrue(BusinessType::moduleEnabled('restaurant', 'events'));

        // Unknown module / unknown / null type fail closed (never inherit modules).
        $this->assertFalse(BusinessType::moduleEnabled('retail', 'does_not_exist'));
        $this->assertFalse(BusinessType::moduleEnabled('bogus_type', 'tables'));
        $this->assertFalse(BusinessType::moduleEnabled(null, 'tables'));
    }

    public function test_module_middleware_allows_every_module_for_every_business(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Every business type can reach every vertical read route (universal).
        foreach (['grocery', 'restaurant', 'bakery', 'medical', 'retail', 'hotel', 'catering', 'wholesale', 'electronics', 'garments', 'general'] as $type) {
            $this->setBusiness($type);
            $this->getJson('/api/v1/restaurant-tables')->assertStatus(200);
            $this->getJson('/api/v1/prescriptions')->assertStatus(200);
            $this->getJson('/api/v1/catering-events')->assertStatus(200);
        }
    }

    public function test_module_middleware_covers_admin_mutations(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Hotel rooms are an admin-only mutation; universal modules mean any
        // business type may manage them (the route is open to all).
        $this->setBusiness('grocery');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-1', 'type' => 'Standard', 'rate_per_night' => 1000,
        ])->assertStatus(201);

        $this->setBusiness('hotel');
        $this->postJson('/api/v1/hotel-rooms', [
            'number' => 'R-2', 'type' => 'Standard', 'rate_per_night' => 1000,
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
            ->assertJsonPath('data.active_modules.rooms', true)
            ->assertJsonPath('data.business_types.electronics', 'Electronics')
            ->assertJsonPath('data.business_types.garments', 'Garments / Clothing');
    }
}
