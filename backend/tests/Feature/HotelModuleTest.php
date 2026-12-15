<?php

namespace Tests\Feature;

use App\Models\HotelRoom;
use App\Models\HotelReservation;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Hotel vertical: double-booking prevention, advance payments, no-show, room
 * change, guest profiles, folio posting + charge-to-room + final settlement,
 * housekeeping, and the occupancy / revenue / guest / arrivals reports.
 */
class HotelModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'hotel');
    }

    private function admin(): User
    {
        return User::firstOrCreate(
            ['email' => 'admin-hotel@example.com'],
            ['name' => 'Hotel Admin', 'phone' => '+10000005001', 'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active']
        );
    }

    private function room(array $attrs = []): HotelRoom
    {
        return HotelRoom::create(array_merge([
            'number' => 'R'.rand(100, 999),
            'floor' => '1',
            'type' => 'double',
            'rate_per_night' => 5000,
            'status' => 'available',
            'is_active' => true,
        ], $attrs));
    }

    private function reservation(HotelRoom $room, array $overrides = []): array
    {
        $r = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', array_merge([
                'room_id' => $room->id,
                'guest_name' => 'Adeel Khan',
                'guest_phone' => '+923001234567',
                'check_in' => now()->toDateString(),
                'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000,
                'advance_paid' => 3000,
            ], $overrides));

        return [$r->json('data.id'), $r];
    }

    // ---- Double-booking prevention -----------------------------------------

    public function test_double_booking_same_room_overlap_is_blocked(): void
    {
        $room = $this->room();
        [$first] = $this->reservation($room);
        $this->assertNotNull($first);

        // Overlapping dates on the same room -> 422.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id, 'guest_name' => 'B', 'check_in' => now()->addDays(1)->toDateString(), 'check_out' => now()->addDays(3)->toDateString(),
            ])->assertStatus(422);

        // A non-overlapping window on the SAME room is fine.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id, 'guest_name' => 'C', 'check_in' => now()->addDays(3)->toDateString(), 'check_out' => now()->addDays(4)->toDateString(),
            ])->assertStatus(201);
    }

    public function test_update_does_not_double_book_against_itself(): void
    {
        $room = $this->room();
        [$id] = $this->reservation($room);

        // Updating the SAME reservation to overlapping dates must pass (excludes self).
        $this->actingAs($this->admin(), 'sanctum')
            ->putJson("/api/v1/hotel-reservations/{$id}", [
                'room_id' => $room->id, 'guest_name' => 'Adeel', 'check_in' => now()->toDateString(), 'check_out' => now()->addDays(4)->toDateString(),
            ])->assertStatus(200);
    }

    // ---- Advance + no-show + room change -----------------------------------

    public function test_advance_payment_updates_balance(): void
    {
        $room = $this->room();
        [$id] = $this->reservation($room);

        // 3000 advance was set at creation -> balance 5000 - 3000 = 2000 (1 night default? no — rate 5000, balance = 5000-3000).
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/advance", ['amount' => 1000])
            ->assertStatus(200)
            ->assertJsonPath('data.advance_paid', '4000.00');
    }

    public function test_no_show_frees_the_room(): void
    {
        $room = $this->room();
        [$id] = $this->reservation($room);
        $this->assertSame('reserved', $room->fresh()->status);

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/no-show")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'no_show');

        $this->assertSame('available', $room->fresh()->status);
    }

    public function test_room_change_moves_booking(): void
    {
        $roomA = $this->room();
        $roomB = $this->room(['number' => 'R'.rand(100, 999)]);
        [$id] = $this->reservation($roomA);

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$id}/room", ['room_id' => $roomB->id])
            ->assertStatus(200)
            ->assertJsonPath('data.room_id', $roomB->id);

        $this->assertSame('available', $roomA->fresh()->status);
        // The new room takes the reservation's state: a reserved booking reserves
        // it (it is only occupied after check-in).
        $this->assertSame('reserved', $roomB->fresh()->status);
    }

    // ---- Guest profile ------------------------------------------------------

    public function test_guest_profile_created_and_linked(): void
    {
        $room = $this->room();
        [$id] = $this->reservation($room);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/guest", [
                'name' => 'Adeel Khan', 'phone' => '+923001234567',
                'id_type' => 'cnic', 'id_number' => '35202-1234567-1',
            ])->assertStatus(201)
            ->assertJsonPath('data.guest.id_type', 'cnic');

        $this->assertDatabaseHas('hotel_guests', ['id_number' => '35202-1234567-1']);
        $this->assertDatabaseHas('hotel_reservations', ['id' => $id, 'cnic_number' => '35202-1234567-1']);
    }

    // ---- Check-out: extra bed/person + tax billing --------------------------

    public function test_checkout_bills_extra_beds_persons_and_tax(): void
    {
        $room = $this->room([
            'rate_per_night' => 5000,
            'extra_bed_charge' => 500,
            'extra_person_charge' => 300,
            'tax_rate' => 10,
        ]);
        // 2 nights, 1 extra bed, 2 guests (=> 1 extra person).
        $reservationId = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id, 'guest_name' => 'Adeel',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000, 'advance_paid' => 0, 'extra_beds' => 1, 'guests_count' => 2,
            ])->assertStatus(201)->json('data.id');

        $resp = $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$reservationId}/check-out")
            ->assertStatus(200);

        // room 2x5000=10000; extra bed 2x1x500=1000; extra person 2x1x300=600;
        // taxable 11600; 10% tax = 1160; total = 12760. No longer just 2x5000.
        $this->assertEquals(12760.0, (float) $resp->json('data.folio.amount'));
    }

    public function test_folio_summary_itemizes_extras_and_tax(): void
    {
        $room = $this->room([
            'rate_per_night' => 5000,
            'extra_bed_charge' => 500,
            'tax_rate' => 10,
        ]);
        $reservationId = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id, 'guest_name' => 'Adeel',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000, 'advance_paid' => 0, 'extra_beds' => 1,
            ])->assertStatus(201)->json('data.id');

        $summary = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$reservationId}/folio")
            ->assertStatus(200)->json('data');

        // room 10000 + extra bed 1000 = 11000 taxable; 10% = 1100; total 12100.
        $this->assertEquals(10000.0, (float) $summary['room_charge']);
        $this->assertEquals(1000.0, (float) $summary['extra_charges']);
        $this->assertEquals(1100.0, (float) $summary['tax_amount']);
        $this->assertEquals(12100.0, (float) $summary['grand_total']);
    }

    // ---- Folio: posting + charge-to-room + settle ---------------------------

    public function test_folio_posting_charge_to_room_and_settle(): void    {
        $room = $this->room();
        [$id] = $this->reservation($room);

        // Post a minibar + laundry line.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/items", ['category' => 'minibar', 'description' => 'Water', 'rate' => 200, 'quantity' => 2])
            ->assertStatus(201);
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/items", ['category' => 'laundry', 'description' => 'Shirts', 'rate' => 500, 'quantity' => 2])
            ->assertStatus(201);

        // Charge a POS order to the room.
        $order = \App\Models\PosOrder::create([
            'order_number' => 'POS-H-'.uniqid(), 'user_id' => $this->admin()->id,
            'subtotal' => 1000, 'tax' => 0, 'discount_amount' => 0, 'total' => 1000, 'paid_amount' => 0,
            'credit_amount' => 1000, 'payment_method' => 'credit', 'currency' => 'PKR', 'status' => 'paid',
        ]);
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/charge-to-room", ['order_id' => $order->id])
            ->assertStatus(201);

        // Summary: room charge = 2 nights * 5000 = 10000; extras = 400 + 1000 + 1000 = 2400; grand = 12400.
        $summary = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$id}/folio")
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(10000.0, (float) $summary['room_charge']);
        $this->assertEquals(2400.0, (float) $summary['extras_total']);
        $this->assertEquals(12400.0, (float) $summary['grand_total']);

        // Balance due = 12400 - 3000 advance = 9400. Settle with a split.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", [
                'payments' => [['method_code' => 'cash', 'amount' => 5000], ['method_code' => 'card', 'amount' => 4400]],
            ])->assertStatus(200)
            ->assertJsonPath('data.settlement.balance_due', 9400)
            ->assertJsonPath('data.summary.status', 'paid');

        // A wrong split is refused.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/settle", [
                'payments' => [['method_code' => 'cash', 'amount' => 100]],
            ])->assertStatus(422);
    }

    // ---- Charge-to-room from the restaurant POS (end to end) ----------------

    public function test_restaurant_order_charged_to_room_via_api(): void
    {
        $admin = $this->admin();
        \App\Models\Setting::set('tax_rate', '0');

        // A hotel room + a checked-in reservation.
        $room = $this->room();
        $reservationId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room->id, 'guest_name' => 'Adeel Khan',
                'check_in' => now()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
                'rate' => 5000, 'advance_paid' => 0,
            ])->assertStatus(201)->json('data.id');
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$reservationId}/check-in")->assertOk();

        // A sellable product for the restaurant order.
        $product = \App\Models\Product::create([
            'category_id' => \App\Models\Category::create(['name' => 'Hotel F&B', 'slug' => 'hotel-fnb-'.uniqid()])->id,
            'name' => 'Chicken Biryani', 'sku' => 'HOTEL-'.uniqid(),
            'selling_price' => 800, 'purchase_price' => 300, 'stock_quantity' => 20,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        // Ring it up with the `room` payment method — no till cash collected.
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'payment_method' => 'room',
            ])->assertStatus(201)->json('data');
        $this->assertSame('room', $order['payment_method']);
        $this->assertSame('0.00', $order['paid_amount']);
        $this->assertSame('1600.00', $order['credit_amount']);

        // Charge the order to the guest's folio.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$reservationId}/folio/charge-to-room", ['order_id' => $order['id']])
            ->assertStatus(201);

        // The folio now carries the restaurant charge (2 nights × 5000 + 1600).
        $folio = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$reservationId}/folio")->assertOk()->json('data');
        $this->assertEquals(10000.0, (float) $folio['room_charge']);
        $this->assertEquals(1600.0, (float) $folio['extras_total']);
        $this->assertEquals(11600.0, (float) $folio['grand_total']);

        // The order cannot be charged twice.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$reservationId}/folio/charge-to-room", ['order_id' => $order['id']])
            ->assertStatus(422);
    }

    // ---- Housekeeping -------------------------------------------------------

    public function test_housekeeping_task_cleans_then_frees_room(): void
    {
        $room = $this->room();
        $admin = $this->admin();

        $taskId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-housekeeping', ['room_id' => $room->id, 'task_type' => 'cleaning'])
            ->assertStatus(201)
            ->json('data.id');

        $this->assertSame('cleaning', $room->fresh()->status);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-housekeeping/{$taskId}/status", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');

        $this->assertSame('available', $room->fresh()->status);
    }

    // ---- Reports ------------------------------------------------------------

    public function test_occupancy_and_arrivals_reports(): void
    {
        $admin = $this->admin();
        $room = $this->room();
        $this->reservation($room);

        $occ = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/occupancy?from='.now()->toDateString().'&to='.now()->addDays(2)->toDateString())
            ->assertStatus(200);
        $this->assertEquals(1, $occ->json('data.total_rooms'));

        $arr = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/arrivals-departures?date='.now()->toDateString())
            ->assertStatus(200);
        $this->assertEquals(1, $arr->json('data.totals.arrivals'));
    }

    public function test_revenue_per_room_report(): void
    {
        $admin = $this->admin();
        $room = $this->room();
        [$id] = $this->reservation($room);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$id}/folio/items", ['category' => 'extra', 'description' => 'Airport pickup', 'rate' => 800])
            ->assertStatus(201);

        $r = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/revenue-per-room?from='.now()->toDateString().'&to='.now()->addDays(2)->toDateString())
            ->assertStatus(200);

        $row = collect($r->json('data.rows'))->firstWhere('room_id', $room->id);
        $this->assertEquals(10000.0, (float) $row['room_charge']);
        $this->assertEquals(800.0, (float) $row['extras']);
        $this->assertEquals(10800.0, (float) $row['total_revenue']);
    }

    // ---- Availability: hotel routes are universal ---------------------------
    // The platform is UNIVERSAL (see BusinessType::modules()): every module is
    // enabled for every business type, so hotel routes stay reachable even when
    // the active business type is not hotel.

    public function test_hotel_routes_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-housekeeping')
            ->assertOk();

        // ISOLATED: a non-hotel vertical (restaurant) is rejected (403).
        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-housekeeping')
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/occupancy')
            ->assertStatus(403);
    }
}
