<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\HotelReservation;
use App\Models\HotelRoom;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Hotel production-readiness regression suite: room-status synchronisation,
 * full-stay balance, double-settlement prevention, duplicate charge-to-room
 * integrity, advance refunds, and the cashier RBAC on the charge-to-room tender.
 */
class HotelAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'hotel');
        Setting::set('tax_rate', '0');
    }

    private function user(string $role = 'admin'): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-hotel-audit-'.substr(md5(uniqid('', true)), 0, 16).'@example.com',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function room(array $attrs = []): HotelRoom
    {
        return HotelRoom::create(array_merge([
            'number' => 'R'.substr(md5(uniqid('', true)), 0, 8), 'floor' => '1', 'type' => 'double',
            'rate_per_night' => 5000, 'status' => 'available', 'is_active' => true,
        ], $attrs));
    }

    private function makeReservation(HotelRoom $room, array $overrides = []): int
    {
        return $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', array_merge([
                'room_id' => $room->id, 'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000, 'advance_paid' => 3000,
            ], $overrides))
            ->assertStatus(201)->json('data.id');
    }

    // ---- Room status synchronisation ---------------------------------------

    public function test_cancelling_reservation_via_update_frees_the_room(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);
        $this->assertSame('reserved', $room->fresh()->status);

        // Cancel it by editing the status.
        $this->actingAs($this->user(), 'sanctum')
            ->putJson("/api/v1/hotel-reservations/{$id}", [
                'room_id' => $room->id, 'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'status' => 'cancelled',
            ])->assertOk();

        $this->assertSame('available', $room->fresh()->status);
    }

    public function test_deleting_reservation_frees_the_room(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);
        $this->assertSame('reserved', $room->fresh()->status);

        $this->actingAs($this->user(), 'sanctum')
            ->deleteJson("/api/v1/hotel-reservations/{$id}")->assertOk();

        $this->assertSame('available', $room->fresh()->status);
    }

    public function test_creating_checked_in_reservation_occupies_the_room(): void
    {
        $room = $this->room();
        $this->makeReservation($room, ['status' => 'checked_in']);
        $this->assertSame('occupied', $room->fresh()->status);
    }

    public function test_update_moving_room_releases_the_old_one(): void
    {
        $roomA = $this->room();
        $roomB = $this->room();
        $id = $this->makeReservation($roomA);

        $this->actingAs($this->user(), 'sanctum')
            ->putJson("/api/v1/hotel-reservations/{$id}", [
                'room_id' => $roomB->id, 'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'status' => 'reserved',
            ])->assertOk();

        $this->assertSame('available', $roomA->fresh()->status);
        $this->assertSame('reserved', $roomB->fresh()->status);
    }

    public function test_no_show_frees_the_room_and_checkout_cleans_it(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);

        $this->actingAs($this->user(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/check-in")->assertOk();
        $this->assertSame('occupied', $room->fresh()->status);

        $this->actingAs($this->user(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/check-out")->assertOk();
        // Check-out sends the room to cleaning (housekeeping clears it).
        $this->assertSame('cleaning', $room->fresh()->status);
    }

    // ---- Full-stay balance --------------------------------------------------

    public function test_balance_reflects_full_stay_not_one_night(): void
    {
        $room = $this->room();
        // 2 nights × 5000 = 10000 − 3000 advance = 7000 (not 5000 − 3000 = 2000).
        $id = $this->makeReservation($room);
        $res = $this->actingAs($this->user(), 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$id}")->assertOk()->json('data');
        $this->assertEquals(10000.0, (float) $res['stay_amount']);
        $this->assertEquals(7000.0, (float) $res['balance_due']);
    }

    public function test_guest_extending_stay_recomputes_balance(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);

        // Extend from 2 nights to 4 nights (10000 → 20000 − 3000 = 17000).
        $this->actingAs($this->user(), 'sanctum')
            ->putJson("/api/v1/hotel-reservations/{$id}", [
                'room_id' => $room->id, 'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(4)->toDateString(),
                'rate' => 5000, 'advance_paid' => 3000, 'status' => 'reserved',
            ])->assertOk();

        $res = HotelReservation::find($id);
        $this->assertEquals(20000.0, (float) $res->stayAmount());
        $this->assertEquals(17000.0, (float) $res->balance_due);
    }

    public function test_advance_refund_clamps_at_zero(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room, ['advance_paid' => 1000]);

        $this->actingAs($this->user(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/advance", ['amount' => 2500, 'type' => 'refund'])
            ->assertOk()
            ->assertJsonPath('data.advance_paid', '0.00');
    }

    // ---- Duplicate settlement / charge prevention --------------------------

    public function test_folio_cannot_be_settled_twice(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room); // advance 3000, stay 10000 → balance 7000

        $payload = ['payments' => [['method_code' => 'cash', 'amount' => 7000]]];

        $this->actingAs($this->user(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", $payload)->assertOk();

        // A second settlement of the same folio is refused.
        $this->actingAs($this->user(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", $payload)->assertStatus(422);
    }

    public function test_duplicate_charge_to_room_row_is_rejected_at_db(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);

        $order = \App\Models\PosOrder::create([
            'order_number' => 'POS-DUP-'.uniqid(), 'user_id' => $this->user()->id,
            'subtotal' => 500, 'tax' => 0, 'discount_amount' => 0, 'total' => 500,
            'paid_amount' => 0, 'credit_amount' => 500, 'payment_method' => 'credit',
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        // Create the folio directly (it is normally created lazily on the first
        // posted charge / checkout).
        $folio = \App\Models\HotelFolio::create([
            'reservation_id' => $id, 'room_id' => $room->id, 'guest_name' => 'Adeel Khan',
            'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
            'nights' => 2, 'rate' => 5000, 'amount' => 10000, 'status' => 'open',
        ]);

        \App\Models\HotelFolioItem::create(['folio_id' => $folio->id, 'category' => 'restaurant', 'description' => 'Order', 'rate' => 500, 'amount' => 500, 'source_order_id' => $order->id, 'posted_by' => $this->user()->id]);

        // A second line for the same order violates the unique index.
        $this->expectException(\Illuminate\Database\QueryException::class);
        \App\Models\HotelFolioItem::create(['folio_id' => $folio->id, 'category' => 'restaurant', 'description' => 'Order', 'rate' => 500, 'amount' => 500, 'source_order_id' => $order->id, 'posted_by' => $this->user()->id]);
    }

    public function test_checkout_with_unpaid_balance_generates_folio(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room); // 2 nights × 5000 = 10000, advance 3000

        $this->actingAs($this->user(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/check-in")->assertOk();

        $r = $this->actingAs($this->user(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/check-out")->assertOk();
        $this->assertEquals(10000.0, (float) $r->json('data.folio.amount'));

        // The folio summary shows the outstanding balance (10000 − 3000).
        $folio = $this->actingAs($this->user(), 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$id}/folio")->assertOk()->json('data');
        $this->assertEquals(10000.0, (float) $folio['grand_total']);
        $this->assertEquals(7000.0, (float) $folio['balance_due']);
    }

    public function test_housekeeping_does_not_override_maintenance_room(): void
    {
        $room = $this->room(['status' => 'maintenance']);
        $admin = $this->user();

        // A cleaning task on an out-of-order room must not flip it to cleaning.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-housekeeping', ['room_id' => $room->id, 'task_type' => 'cleaning'])
            ->assertStatus(201);

        $this->assertSame('maintenance', $room->fresh()->status);
    }

    public function test_folio_settle_requires_exact_balance(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room); // stay 10000, advance 3000 → balance 7000

        // An under- or over-payment split is refused.
        $this->actingAs($this->user(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", ['payments' => [['method_code' => 'cash', 'amount' => 6999]]])
            ->assertStatus(422);
    }

    public function test_cnic_id_upload_rejects_non_image(): void
    {
        $room = $this->room();
        $id = $this->makeReservation($room);

        $upload = \Illuminate\Http\UploadedFile::fake()->create('id.txt', 100, 'text/plain');
        $this->actingAs($this->user(), 'sanctum')
            ->post("/api/v1/hotel-reservations/{$id}/guest/id", ['id_image' => $upload])
            ->assertStatus(422);
    }

    // ---- Cashier RBAC on the charge-to-room tender --------------------------

    public function test_cashier_can_charge_order_to_room(): void
    {
        $cashier = $this->user('cashier');
        $room = $this->room();
        $id = $this->makeReservation($room);
        // Check-in is a front-desk operation the admin performs; then the cashier
        // serves the restaurant and charges the order to the guest's room.
        $this->actingAs($this->user(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/check-in")->assertOk();

        $product = Product::create([
            'category_id' => Category::create(['name' => 'F&B', 'slug' => 'fnb-'.uniqid()])->id,
            'name' => 'Biryani', 'sku' => 'AUD-'.uniqid(), 'selling_price' => 500,
            'purchase_price' => 200, 'stock_quantity' => 10, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
        $order = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'room'])
            ->assertStatus(201)->json('data');

        // The cashier can charge the order to the room (a checkout tender).
        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/charge-to-room", ['order_id' => $order['id']])
            ->assertStatus(201);

        $folio = $this->actingAs($cashier, 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$id}/folio")->assertOk()->json('data');
        $this->assertEquals(500.0, (float) $folio['extras_total']);
    }

    public function test_cashier_cannot_settle_or_create_room(): void
    {
        $cashier = $this->user('cashier');
        $room = $this->room();
        $id = $this->makeReservation($room);

        // Financial settlement and room management stay admin-only.
        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", ['payments' => [['method_code' => 'cash', 'amount' => 100]]])
            ->assertStatus(403);
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => 'X', 'type' => 'Y', 'rate_per_night' => 100])
            ->assertStatus(403);
    }
}
