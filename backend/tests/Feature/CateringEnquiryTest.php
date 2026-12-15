<?php

namespace Tests\Feature;

use App\Models\CateringEnquiry;
use App\Models\CateringEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CateringEnquiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set('business_type', 'catering');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-enq@example.com', 'phone' => '+10000006001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-enq@example.com', 'phone' => '+10000006002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Ahmed Raza',
            'contact_number' => '+923001234567',
            'event_type' => 'wedding',
            'event_date' => '2026-12-25',
            'expected_guests' => 200,
            'venue' => 'Karachi Marriott',
            'estimated_budget' => 250000,
            'status' => 'new',
        ], $overrides);
    }

    public function test_admin_can_create_enquiry(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/catering-enquiries', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('data.customer_name', 'Ahmed Raza')
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.estimated_budget', '250000.00');
    }

    public function test_index_filters_by_status_and_search(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-enquiries', $this->payload(['customer_name' => 'Ali Khan', 'status' => 'contacted']))->assertStatus(201);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-enquiries', $this->payload(['customer_name' => 'Fatima Noor', 'status' => 'new']))->assertStatus(201);

        // Status filter.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/catering-enquiries?status=contacted')
            ->assertOk()->assertJsonPath('data.meta.total', 1);

        // Search by customer name.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/catering-enquiries?q=Fatima')
            ->assertOk()->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.customer_name', 'Fatima Noor');
    }

    public function test_update_and_archive_and_restore(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-enquiries', $this->payload())
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/catering-enquiries/{$id}", $this->payload(['status' => 'quotation_sent', 'expected_guests' => 300]))
            ->assertOk()->assertJsonPath('data.status', 'quotation_sent')->assertJsonPath('data.expected_guests', 300);

        // Archive (soft delete) → excluded from the default index.
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/catering-enquiries/{$id}")->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/catering-enquiries')->assertJsonPath('data.meta.total', 0);
        $this->assertSoftDeleted('catering_enquiries', ['id' => $id]);

        // Restore → visible again.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/catering-enquiries/{$id}/restore")->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/catering-enquiries')->assertJsonPath('data.meta.total', 1);
    }

    public function test_convert_creates_booking_without_duplicates(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-enquiries', $this->payload())
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-enquiries/{$id}/convert")
            ->assertStatus(201)
            ->assertJsonPath('data.converted', true)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonStructure(['event' => ['id', 'title', 'status']]);

        $this->assertDatabaseHas('catering_events', ['client_name' => 'Ahmed Raza', 'status' => 'booked']);
        $this->assertSame(1, CateringEvent::count());

        // Converting again is idempotent — no duplicate booking.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-enquiries/{$id}/convert")
            ->assertOk();
        $this->assertSame(1, CateringEvent::count());
    }

    public function test_business_isolation_blocks_foreign_enquiry(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-enquiries', $this->payload())
            ->assertStatus(201)->json('data.id');

        // Switch to a different vertical; the catering enquiry must be unreachable.
        \App\Models\Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/catering-enquiries/{$id}")
            ->assertStatus(403);
    }

    public function test_cashier_cannot_create_enquiry(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/catering-enquiries', $this->payload())
            ->assertStatus(403);
    }
}
