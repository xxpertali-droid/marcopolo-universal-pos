<?php

namespace Tests\Feature;

use App\Models\CateringEquipment;
use App\Models\CateringEquipmentIssue;
use App\Models\CateringEvent;
use App\Models\CateringPayment;
use App\Models\CateringStaffAssignment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Catering operations modules wired from the staged models:
 *  - equipment fleet CRUD (business-scoped, delete blocked while issued)
 *  - staff assignments (cook/waiter/helper, charge/paid, event-scoped)
 *  - equipment issues (draw down the fleet; partial/full return w/ missing/damaged)
 *  - delivery & logistics (vehicle, driver, setup time — upsert per event)
 *  - payment ledger (advance/installment rows, auto receipt, advance_paid sync)
 */
class CateringOpsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'catering');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-catops@example.com', 'phone' => '+10000005031',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-catops@example.com', 'phone' => '+10000005032',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function event(int $total = 50000): CateringEvent
    {
        return CateringEvent::create([
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-01-20',
            'guests' => 100, 'total' => $total, 'advance_paid' => 0, 'status' => 'confirmed',
            'business_type' => 'catering',
        ]);
    }

    public function test_equipment_fleet_crud_and_scoping(): void
    {
        Sanctum::actingAs($this->admin());

        $id = $this->postJson('/api/v1/catering-equipment', [
            'name' => 'Biryani Deg', 'type' => 'deg', 'quantity' => 10, 'unit' => 'pc',
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('catering_equipment', ['id' => $id, 'business_type' => 'catering', 'quantity' => 10]);

        $this->getJson('/api/v1/catering-equipment')->assertOk()
            ->assertJsonPath('data.items.0.name', 'Biryani Deg');

        $this->putJson("/api/v1/catering-equipment/{$id}", ['quantity' => 8, 'is_active' => false])
            ->assertOk()->assertJsonPath('data.quantity', 8);

        // A different vertical never sees the fleet.
        Setting::set('business_type', 'hotel');
        $this->getJson('/api/v1/catering-equipment')->assertOk()->assertJsonPath('data.meta.total', 0);
    }

    public function test_equipment_delete_blocked_while_issued(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();

        $equipId = $this->postJson('/api/v1/catering-equipment', ['name' => 'Tent', 'type' => 'tents', 'quantity' => 5])->json('data.id');
        $issueId = $this->postJson('/api/v1/catering-equipment-issues', [
            'catering_event_id' => $event->id, 'catering_equipment_id' => $equipId, 'quantity_issued' => 3,
        ])->assertStatus(201)->json('data.id');

        // Fleet drawn down.
        $this->assertDatabaseHas('catering_equipment', ['id' => $equipId, 'quantity' => 2]);
        $this->deleteJson("/api/v1/catering-equipment/{$equipId}")->assertStatus(422);

        // Return everything → fleet restored → delete allowed.
        $this->putJson("/api/v1/catering-equipment-issues/{$issueId}", ['quantity_returned' => 3])
            ->assertOk()->assertJsonPath('data.status', 'returned');
        $this->assertDatabaseHas('catering_equipment', ['id' => $equipId, 'quantity' => 5]);
        $this->deleteJson("/api/v1/catering-equipment/{$equipId}")->assertOk();
    }

    public function test_equipment_issue_rejects_more_than_on_hand(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();
        $equipId = $this->postJson('/api/v1/catering-equipment', ['name' => 'Chairs', 'type' => 'chairs', 'quantity' => 10])->json('data.id');

        $this->postJson('/api/v1/catering-equipment-issues', [
            'catering_event_id' => $event->id, 'catering_equipment_id' => $equipId, 'quantity_issued' => 11,
        ])->assertStatus(422);
    }

    public function test_equipment_issue_partial_return_with_missing_damaged(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();
        $equipId = $this->postJson('/api/v1/catering-equipment', ['name' => 'Crockery', 'type' => 'crockery', 'quantity' => 20])->json('data.id');
        $issueId = $this->postJson('/api/v1/catering-equipment-issues', [
            'catering_event_id' => $event->id, 'catering_equipment_id' => $equipId, 'quantity_issued' => 12,
        ])->json('data.id');

        // Return 10 whole + 1 missing + 1 damaged.
        $this->putJson("/api/v1/catering-equipment-issues/{$issueId}", [
            'quantity_returned' => 10, 'quantity_missing' => 1, 'quantity_damaged' => 1,
        ])->assertOk()->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.outstanding', 0);

        // Fleet back up by exactly the whole items returned (missing/damaged not returned).
        $this->assertDatabaseHas('catering_equipment', ['id' => $equipId, 'quantity' => 18]);
        $this->assertDatabaseHas('catering_equipment_issues', [
            'id' => $issueId, 'quantity_returned' => 10, 'quantity_missing' => 1, 'quantity_damaged' => 1, 'status' => 'returned',
        ]);
    }

    public function test_staff_assignment_crud_and_scoping(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();
        $staff = User::create([
            'name' => 'Staff', 'email' => 'staff-catops@example.com', 'phone' => '+10000005033',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $id = $this->postJson('/api/v1/catering-staff', [
            'catering_event_id' => $event->id, 'user_id' => $staff->id, 'staff_role' => 'cook', 'charge' => 8000,
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('catering_staff_assignments', ['id' => $id, 'staff_role' => 'cook', 'charge' => '8000.00']);

        $this->putJson("/api/v1/catering-staff/{$id}", ['paid' => 3000])
            ->assertOk()->assertJsonPath('data.balance', 5000);

        $this->deleteJson("/api/v1/catering-staff/{$id}")->assertOk();
        $this->assertDatabaseMissing('catering_staff_assignments', ['id' => $id]);
    }

    public function test_delivery_upsert_per_event(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();

        $this->putJson("/api/v1/catering-events/{$event->id}/delivery", [
            'vehicle' => 'HiAce-1234', 'driver_name' => 'Rashid', 'setup_time' => '2027-01-20 10:00',
        ])->assertOk()->assertJsonPath('data.vehicle', 'HiAce-1234');

        $this->putJson("/api/v1/catering-events/{$event->id}/delivery", [
            'vehicle' => 'Truck-99', 'driver_name' => 'Rashid', 'delivered_at' => '2027-01-20 18:00',
        ])->assertOk()->assertJsonPath('data.vehicle', 'Truck-99');

        // Upsert — still one row for the event.
        $this->assertDatabaseCount('catering_deliveries', 1);
        $this->getJson("/api/v1/catering-events/{$event->id}/delivery")->assertOk()->assertJsonPath('data.driver_name', 'Rashid');
    }

    public function test_payment_ledger_records_and_syncs_advance(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event(total: 50000);

        $receipt = $this->postJson('/api/v1/catering-payments', [
            'catering_event_id' => $event->id, 'amount' => 20000, 'method' => 'bank_transfer', 'reference' => 'BANK-77',
        ])->assertStatus(201);

        $this->assertNotEmpty($receipt->json('data.receipt_no'));
        $this->assertDatabaseHas('catering_payments', ['catering_event_id' => $event->id, 'amount' => '20000.00', 'method' => 'bank_transfer']);
        $this->assertDatabaseHas('catering_events', ['id' => $event->id, 'advance_paid' => '20000.00']);

        // A second installment pushes advance_paid up.
        $this->postJson('/api/v1/catering-payments', [
            'catering_event_id' => $event->id, 'amount' => 15000, 'method' => 'cash',
        ])->assertStatus(201);
        $this->assertDatabaseHas('catering_events', ['id' => $event->id, 'advance_paid' => '35000.00']);

        // Deleting a row reverses the advance.
        $paymentId = CateringPayment::where('catering_event_id', $event->id)->latest('id')->value('id');
        $this->deleteJson("/api/v1/catering-payments/{$paymentId}")->assertOk();
        $this->assertDatabaseHas('catering_events', ['id' => $event->id, 'advance_paid' => '20000.00']);
    }

    public function test_payment_rejected_on_terminal_event(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event();
        $event->update(['status' => 'cancelled']);

        $this->postJson('/api/v1/catering-payments', [
            'catering_event_id' => $event->id, 'amount' => 1000,
        ])->assertStatus(422);
    }

    public function test_advance_endpoint_also_writes_ledger_row(): void
    {
        Sanctum::actingAs($this->admin());
        $event = $this->event(total: 50000);

        $this->postJson("/api/v1/catering-events/{$event->id}/advance", ['amount' => 12000])->assertOk();

        $this->assertDatabaseHas('catering_events', ['id' => $event->id, 'advance_paid' => '12000.00']);
        $this->assertDatabaseHas('catering_payments', ['catering_event_id' => $event->id, 'amount' => '12000.00']);
    }

    public function test_cashier_blocked_from_catering_ops_mutations(): void
    {
        Sanctum::actingAs($this->cashier());
        $event = $this->event();

        $this->postJson('/api/v1/catering-equipment', ['name' => 'X', 'quantity' => 1])->assertStatus(403);
        $this->postJson('/api/v1/catering-staff', [
            'catering_event_id' => $event->id, 'staff_role' => 'waiter',
        ])->assertStatus(403);
        $this->postJson('/api/v1/catering-payments', [
            'catering_event_id' => $event->id, 'amount' => 100,
        ])->assertStatus(403);
    }
}
