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
            // UNIVERSAL: every module is live for every business type.
            ->assertJsonPath('data.active_modules.tables', true)
            ->assertJsonPath('data.active_modules.rooms', true)
            ->assertJsonPath('data.active_modules.events', true)
            ->assertJsonPath('data.active_modules.prescriptions', true);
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

    public function test_each_business_type_resolves_and_has_module_map(): void
    {
        foreach (array_keys(BusinessType::all()) as $type) {
            $this->assertTrue(BusinessType::isValid($type));
            // UNIVERSAL: every vertical (including `general`) activates every
            // module, so no business type has an empty module map.
            $this->assertNotEmpty(BusinessType::modulesFor($type), "{$type} should activate modules");
        }

        $this->assertFalse(BusinessType::isValid('nonsense'));
        $this->assertSame(BusinessType::DEFAULT, BusinessType::resolve(null));
        $this->assertSame('hotel', BusinessType::resolve('hotel'));
    }
}
