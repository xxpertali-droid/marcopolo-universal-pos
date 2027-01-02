<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Device;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceHubTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@dev.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    public function test_admin_can_register_a_scanner_and_receives_raw_token_once(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $branch = $this->branch();

        $r = $this->postJson('/api/v1/devices', [
            'name' => 'Counter Scanner',
            'device_type' => 'usb_scanner',
            'identifier' => 'USB-SCAN-001',
            'branch_id' => $branch->id,
            'manufacturer' => 'Zebra',
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.device_type', 'usb_scanner')
            ->assertJsonPath('data.device_category', 'scanner')
            ->assertJsonPath('data.branch', 'Main')
            ->assertJsonPath('data.permissions.scan_products', true)
            ->assertJsonMissingPath('data.device_token'); // token is hashed, never serialized

        $token = $r->json('data.token');
        $this->assertNotNull($token);
        $this->assertSame(64, strlen($token));

        // The raw token is hashed in the DB — never stored raw.
        $this->assertNotSame($token, Device::first()->device_token);
        $this->assertSame(64, strlen((string) Device::first()->device_token));

        // A registration always records a real activity row.
        $this->assertDatabaseHas('device_activity_logs', [
            'device_id' => Device::first()->id,
            'event' => 'registered',
        ]);
    }

    public function test_category_is_derived_from_type_so_a_scanner_is_never_a_printer(): void
    {
        $this->setBusiness('retail');
        Sanctum::actingAs($this->user('admin'));

        $r = $this->postJson('/api/v1/devices', [
            'name' => 'KOT Printer',
            'device_type' => 'kitchen_printer',
            'identifier' => 'KOT-001',
        ]);

        $r->assertStatus(201)->assertJsonPath('data.device_category', 'printer');

        $this->postJson('/api/v1/devices', [
            'name' => 'Bad Type',
            'device_type' => 'scanner_printer_hybrid',
            'identifier' => 'BAD-001',
        ])->assertStatus(422);
    }

    public function test_device_is_stamped_with_active_business_type(): void
    {
        $this->setBusiness('grocery');
        Sanctum::actingAs($this->user('admin'));

        $this->postJson('/api/v1/devices', [
            'name' => 'Weighing Scale',
            'device_type' => 'weighing_scale',
            'identifier' => 'SCALE-001',
        ])->assertStatus(201);

        $this->assertDatabaseHas('devices', ['identifier' => 'SCALE-001', 'business_type' => 'grocery']);
    }

    public function test_cashier_can_list_devices_but_not_manage_them(): void
    {
        $this->setBusiness('retail');
        Device::create([
            'business_type' => 'retail', 'name' => 'Scan', 'device_type' => 'usb_scanner',
            'device_category' => 'scanner', 'identifier' => 'L1', 'is_active' => true,
        ]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/devices')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/devices', [
            'name' => 'X', 'device_type' => 'usb_scanner', 'identifier' => 'X-1',
        ])->assertStatus(403);
    }

    public function test_devices_are_isolated_by_business_type(): void
    {
        $this->setBusiness('retail');
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/devices', ['name' => 'Retail Scan', 'device_type' => 'usb_scanner', 'identifier' => 'R-1'])->assertStatus(201);

        $this->setBusiness('grocery');
        $this->getJson('/api/v1/devices')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_revoke_clears_token_and_keeps_history(): void
    {
        $this->setBusiness('retail');
        Sanctum::actingAs($this->user('admin'));
        $device = Device::create([
            'business_type' => 'retail', 'name' => 'Terminal', 'device_type' => 'pos_terminal',
            'device_category' => 'computer', 'identifier' => 'T-1', 'is_active' => true,
            'device_token' => hash('sha256', 'rawtoken'), 'token_issued_at' => now(),
        ]);

        $this->postJson("/api/v1/devices/{$device->id}/revoke")
            ->assertOk()
            ->assertJsonPath('data.is_authorized', false);

        $this->assertDatabaseHas('devices', ['id' => $device->id, 'is_active' => false]);
        $this->assertDatabaseHas('device_activity_logs', ['device_id' => $device->id, 'event' => 'revoked']);
    }

    public function test_remote_logout_clears_assigned_user(): void
    {
        $this->setBusiness('retail');
        $waiter = $this->user('staff');
        $device = Device::create([
            'business_type' => 'retail', 'name' => 'Waiter Tablet', 'device_type' => 'android_tablet',
            'device_category' => 'mobile', 'identifier' => 'TAB-1', 'assigned_user_id' => $waiter->id,
        ]);

        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/devices/{$device->id}/logout")
            ->assertOk()
            ->assertJsonPath('data.assigned_user_id', null);
    }

    public function test_device_token_authenticates_heartbeat(): void
    {
        $this->setBusiness('retail');
        $device = Device::create([
            'business_type' => 'retail', 'name' => 'Printer', 'device_type' => 'network_receipt',
            'device_category' => 'printer', 'identifier' => 'P-1',
            'device_token' => hash('sha256', 'secret-token'), 'token_issued_at' => now(),
        ]);

        $this->postJson('/api/v1/devices/heartbeat', ['token' => 'secret-token', 'status' => 'online'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('devices', ['id' => $device->id, 'connection_status' => 'online']);
        $this->assertNotNull($device->fresh()->last_active_at);
        $this->assertDatabaseHas('device_activity_logs', ['device_id' => $device->id, 'event' => 'connected']);

        // A revoked device's token no longer authenticates.
        $device->revoke();
        $this->postJson('/api/v1/devices/heartbeat', ['token' => 'secret-token'])->assertStatus(401);
    }

    public function test_activity_log_is_scoped_and_paginated(): void
    {
        $this->setBusiness('retail');
        Sanctum::actingAs($this->user('admin'));
        $device = Device::create([
            'business_type' => 'retail', 'name' => 'Scale', 'device_type' => 'weighing_scale',
            'device_category' => 'other', 'identifier' => 'S-1',
        ]);
        $device->markConnection('online', '127.0.0.1');
        $device->markConnection('offline', '127.0.0.1');

        $this->getJson("/api/v1/devices/{$device->id}/activity")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_cannot_reach_another_business_device_by_id(): void
    {
        $this->setBusiness('retail');
        $foreign = Device::create([
            'business_type' => 'hotel', 'name' => 'Hotel Device', 'device_type' => 'pos_terminal',
            'device_category' => 'computer', 'identifier' => 'HOTEL-1',
        ]);

        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/v1/devices/{$foreign->id}", ['name' => 'Hack'])->assertStatus(403);
    }

    public function test_barcode_engine_resolves_variant_before_product(): void
    {
        $this->setBusiness('garments');
        $cat = \App\Models\Category::create(['name' => 'Cat', 'slug' => 'cat']);
        $product = Product::create([
            'category_id' => $cat->id, 'name' => 'Shirt', 'sku' => 'SHIRT', 'barcode' => 'PROD-CODE',
            'selling_price' => 20, 'purchase_price' => 5, 'stock_quantity' => 10, 'is_active' => true,
            'business_type' => 'garments',
        ]);
        ProductVariant::create([
            'product_id' => $product->id, 'name' => 'L Red', 'size' => 'L', 'color' => 'Red',
            'sku' => 'SHIRT-L-RED', 'barcode' => 'VAR-CODE', 'price' => 25,
        ]);

        Sanctum::actingAs($this->user('cashier'));
        $r = $this->getJson('/api/v1/barcode/lookup?code=VAR-CODE');

        $r->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.via', 'variant')
            ->assertJsonPath('data.variant.barcode', 'VAR-CODE')
            ->assertJsonPath('data.unit_price', 25);
    }

    public function test_barcode_engine_returns_unknown_with_format(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $r = $this->postJson('/api/v1/barcode/lookup', ['code' => '9999999999999']);

        $r->assertOk()->assertJsonPath('data.found', false)->assertJsonPath('data.barcode', '9999999999999');
    }

    public function test_barcode_engine_detects_ean13_and_check_digit(): void
    {
        Sanctum::actingAs($this->user('cashier'));

        // A valid EAN-13.
        $this->getJson('/api/v1/barcode/detect?code=4006381333931')
            ->assertOk()
            ->assertJsonPath('data.format', 'EAN-13')
            ->assertJsonPath('data.valid_ean', true);

        // A barcode with a wrong check digit is reported invalid.
        $this->getJson('/api/v1/barcode/detect?code=4006381333932')
            ->assertOk()
            ->assertJsonPath('data.valid_ean', false);
    }

    public function test_generated_ean13_has_valid_check_digit(): void
    {
        $engine = new \App\Services\BarcodeEngine();
        $code = $engine->generateEan13('123456789012');
        $this->assertTrue($engine->isValidEan($code));
    }
}
