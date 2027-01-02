<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CateringEvent;
use App\Models\CateringEventReservation;
use App\Models\CateringPayment;
use App\Models\CateringProductionPlan;
use App\Models\CateringVenue;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Catering & event management expansion:
 *  - package builder + apply, venue management, contracts
 *  - versioned quotations (guest/menu changes keep history)
 *  - payment milestones, invoices, refunds
 *  - recipe scaling + production planning + consumption + leftovers
 *  - ingredient reservation + no double stock deduction across events
 *  - costing breakdown, profitability and the reporting suite
 *  - customer event history
 */
class CateringModuleExpansionTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-catexp@example.com', 'phone' => '+10000006001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function dish(string $name, string $sku, float $price, float $purchase, int $stock = 100): Product
    {
        $category = Category::firstOrCreate(['name' => 'Catering', 'slug' => 'catering']);

        return Product::create([
            'category_id' => $category->id, 'name' => $name, 'sku' => $sku,
            'purchase_price' => $purchase, 'selling_price' => $price,
            'stock_quantity' => $stock, 'low_stock_threshold' => 5, 'is_active' => true,
            'business_type' => 'catering',
        ]);
    }

    private function event(array $overrides = []): CateringEvent
    {
        return CateringEvent::create(array_merge([
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-02-20',
            'guests' => 100, 'total' => 50000, 'advance_paid' => 0, 'status' => 'quotation',
            'business_type' => 'catering', 'menu' => [],
        ], $overrides));
    }

    private function recipe(Product $dish, Product $ingredient, float $qty = 2): Recipe
    {
        $recipe = Recipe::create([
            'product_id' => $dish->id, 'name' => $dish->name.' recipe', 'yield_qty' => 10,
            'cost' => 100, 'packaging_cost' => 5, 'is_active' => true,
        ]);
        RecipeIngredient::create([
            'recipe_id' => $recipe->id, 'ingredient_product_id' => $ingredient->id,
            'qty' => $qty, 'unit' => 'kg', 'wastage_percent' => 0,
        ]);

        return $recipe;
    }

    public function test_full_workflow_quotation_to_completion_and_profitability(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $biryani = $this->dish('Biryani', 'CAT-EXP-1', 500, 200, 200);
        $ingredient = $this->dish('Rice', 'CAT-ING-1', 10, 4, 500);
        $this->recipe($biryani, $ingredient, 2); // yield 10, 2kg rice/batch -> 0.4kg per plate

        // 1. Create event with a menu + per-head pricing.
        $eventId = $this->postJson('/api/v1/catering-events', [
            'title' => 'Wedding Dinner', 'client_name' => 'Ahmed', 'event_date' => '2027-03-01',
            'guests' => 100, 'pricing_mode' => 'per_head', 'per_head_rate' => 500,
            'menu' => [['product_id' => $biryani->id, 'quantity' => 100]],
            'status' => 'quotation',
        ])->assertStatus(201)->json('data.id');

        $event = CateringEvent::findOrFail($eventId);
        $this->assertEquals(50000, (float) $event->total);

        // 2. Venue + package apply.
        $venueId = $this->postJson('/api/v1/catering-venues', [
            'name' => 'Royal Hall', 'capacity' => 300, 'rental_cost' => 5000,
        ])->assertStatus(201)->json('data.id');
        $this->assertDatabaseHas('catering_venues', ['id' => $venueId, 'business_type' => 'catering']);

        $packageId = $this->postJson('/api/v1/catering-packages', [
            'name' => 'Gold', 'pricing_mode' => 'per_head', 'per_head_rate' => 600,
            'min_guests' => 50, 'items' => [['product_id' => $biryani->id, 'quantity' => 120]],
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/catering-events/{$eventId}/apply-package", [
            'package_id' => $packageId, 'replace_menu' => true,
        ])->assertOk()->assertJsonPath('data.package_id', $packageId);

        $event->refresh();
        $this->assertEquals(60000, (float) $event->total); // 600 × 100
        $this->assertCount(1, $event->menu);

        // 3. Add venue link + staff + equipment rental + delivery cost + manual cost.
        $this->putJson("/api/v1/catering-events/{$eventId}", [
            'title' => 'Wedding Dinner', 'client_name' => 'Ahmed', 'event_date' => '2027-03-01',
            'guests' => 100, 'venue_id' => $venueId, 'pricing_mode' => 'per_head', 'per_head_rate' => 600,
            'menu' => $event->menu, 'status' => 'confirmed',
        ])->assertOk();

        $this->postJson('/api/v1/catering-staff', [
            'catering_event_id' => $eventId, 'staff_role' => 'cook', 'charge' => 4000,
        ])->assertStatus(201);

        $equipId = $this->postJson('/api/v1/catering-equipment', [
            'name' => 'Deg', 'type' => 'deg', 'quantity' => 5,
        ])->json('data.id');
        $this->postJson('/api/v1/catering-equipment-issues', [
            'catering_event_id' => $eventId, 'catering_equipment_id' => $equipId,
            'quantity_issued' => 2, 'rental_charge' => 1500,
        ])->assertStatus(201);

        $this->putJson("/api/v1/catering-events/{$eventId}/delivery", [
            'vehicle' => 'Truck', 'scheduled_at' => '2027-03-01 15:00:00', 'cost' => 2000, 'status' => 'scheduled',
        ])->assertOk();

        $this->postJson('/api/v1/catering-costs', [
            'catering_event_id' => $eventId, 'category' => 'additional',
            'description' => 'Decor', 'amount' => 1000,
        ])->assertStatus(201);

        // 4. Payment milestones: 50% advance + 50% final, pay both.
        $m1 = $this->postJson('/api/v1/catering-milestones', [
            'catering_event_id' => $eventId, 'label' => 'Advance', 'percentage' => 50, 'due_date' => '2027-02-01',
        ])->assertStatus(201)->json('data');
        $this->assertEquals(30000, $m1['amount']);

        $this->postJson("/api/v1/catering-milestones/{$m1['id']}/pay", ['method' => 'cash'])
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'advance_paid' => '30000.00']);
        $this->assertDatabaseHas('catering_payments', ['catering_event_id' => $eventId, 'amount' => '30000.00']);

        // 5. Recipe scaling + production plan + consumption + leftovers.
        $this->postJson("/api/v1/catering-events/{$eventId}/recipes", [
            'recipe_id' => Recipe::first()->id, 'guests' => 100,
        ])->assertStatus(201)->assertJsonPath('data.batches', 10);

        $planId = $this->postJson('/api/v1/catering-production-plans', [
            'catering_event_id' => $eventId, 'production_date' => '2027-02-28', 'status' => 'scheduled', 'generate' => true,
        ])->assertStatus(201)->json('data.id');

        $this->assertGreaterThanOrEqual(2, CateringProductionPlan::findOrFail($planId)->items()->count());

        $this->postJson('/api/v1/catering-consumptions', [
            'catering_event_id' => $eventId, 'product_id' => $ingredient->id,
            'planned_qty' => 20, 'consumed_qty' => 18, 'unit_cost' => 4,
        ])->assertStatus(201)->assertJsonPath('data.total_cost', 72);

        $this->postJson('/api/v1/catering-leftovers', [
            'catering_event_id' => $eventId, 'name' => 'Biryani', 'quantity' => 5, 'unit' => 'portion',
            'disposition' => 'donated', 'value' => 250,
        ])->assertStatus(201);

        // 6. Invoice + payment + refund.
        $invoice = $this->postJson('/api/v1/catering-invoices', ['catering_event_id' => $eventId])
            ->assertStatus(201)->json('data');
        $this->assertEquals(60000, $invoice['amount']);
        $this->assertEquals(30000, $invoice['paid_amount']);
        $this->postJson("/api/v1/catering-invoices/{$invoice['id']}/pay", ['amount' => 30000])
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $this->postJson('/api/v1/catering-refunds', [
            'catering_event_id' => $eventId, 'amount' => 1000, 'reason' => 'Fewer guests', 'status' => 'approved',
        ])->assertStatus(201);
        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'advance_paid' => '29000.00']);

        // 7. Contract.
        $this->putJson("/api/v1/catering-events/{$eventId}/contract", [
            'contract_no' => 'CT-001', 'status' => 'signed', 'signed_by' => 'Ahmed',
        ])->assertOk()->assertJsonPath('data.status', 'signed');

        // 8. Costing breakdown + profitability.
        $costing = $this->getJson("/api/v1/catering-events/{$eventId}/costing")->assertOk()->json('data');
        $this->assertEquals(4000, $costing['categories']['labour']);
        $this->assertEquals(1500, $costing['categories']['equipment']);
        $this->assertEquals(2000, $costing['categories']['transportation']);
        // Additional = manual Decor (1000) + linked venue rental (5000).
        $this->assertEquals(6000, $costing['categories']['additional']);
        $this->assertEquals(59000, $costing['revenue']);
        $this->assertGreaterThan(0, $costing['total_cost']);
        $this->assertArrayHasKey('margin_percent', $costing);

        // 9. Complete event -> stock deducted exactly once.
        $stockBefore = $biryani->fresh()->stock_quantity;
        $this->postJson("/api/v1/catering-events/{$eventId}/complete")->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $afterFirst = $biryani->fresh()->stock_quantity;
        $this->assertEquals($stockBefore - 120, $afterFirst);

        $this->postJson("/api/v1/catering-events/{$eventId}/complete")->assertOk();
        $this->assertEquals($afterFirst, $biryani->fresh()->stock_quantity, 'Completion must not deduct stock twice');

        // 10. Reports contain every section.
        $reports = $this->getJson('/api/v1/catering-reports')->assertOk()->json('data');
        foreach ([
            'upcoming_events', 'revenue', 'costing', 'profitability', 'guest_based',
            'advances', 'outstanding', 'production_consumption', 'staff_performance', 'delivery_performance',
        ] as $section) {
            $this->assertArrayHasKey($section, $reports, "Report section {$section} missing");
        }
        $this->assertEquals(59000, $reports['revenue']['net']);
    }

    public function test_guest_and_menu_changes_preserve_historical_quotations(): void
    {
        Sanctum::actingAs($this->admin());
        $dish = $this->dish('Biryani', 'CAT-Q-1', 500, 200, 500);

        $eventId = $this->postJson('/api/v1/catering-events', [
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-03-01',
            'guests' => 100, 'pricing_mode' => 'per_head', 'per_head_rate' => 500,
            'menu' => [['product_id' => $dish->id, 'quantity' => 100]],
        ])->assertStatus(201)->json('data.id');

        // Change guest count + menu.
        $this->putJson("/api/v1/catering-events/{$eventId}", [
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-03-01',
            'guests' => 150, 'pricing_mode' => 'per_head', 'per_head_rate' => 500,
            'menu' => [['product_id' => $dish->id, 'quantity' => 150]],
        ])->assertOk();

        $quotes = $this->getJson("/api/v1/catering-quotes?catering_event_id={$eventId}")->assertOk()->json('data');
        $this->assertCount(2, $quotes);
        $this->assertEquals(150, $quotes[0]['guest_count']); // latest first
        $this->assertEquals(100, $quotes[1]['guest_count']); // original preserved
        $this->assertEquals(50000, (float) $quotes[1]['total']);
    }

    public function test_reservations_and_simultaneous_events_never_double_deduct_stock(): void
    {
        Sanctum::actingAs($this->admin());
        $dish = $this->dish('Biryani', 'CAT-R-1', 500, 200, 100);

        $e1 = $this->event(['menu' => [['product_id' => $dish->id, 'quantity' => 60, 'unit_price' => 500]], 'total' => 30000]);
        $e2 = $this->event(['menu' => [['product_id' => $dish->id, 'quantity' => 60, 'unit_price' => 500]], 'total' => 30000]);

        // First event reserves 60 of 100 — succeeds.
        $this->postJson("/api/v1/catering-events/{$e1->id}/reserve")->assertStatus(201);

        // Second event needs 60 more but only 40 is unreserved — rejected.
        $this->postJson("/api/v1/catering-events/{$e2->id}/reserve")
            ->assertStatus(422);

        $this->assertDatabaseCount('catering_event_reservations', 1);
        $this->assertDatabaseHas('catering_event_reservations', [
            'catering_event_id' => $e1->id, 'product_id' => $dish->id, 'status' => 'reserved',
        ]);

        // Re-reserving the same event is idempotent (replaces, does not add).
        $this->postJson("/api/v1/catering-events/{$e1->id}/reserve")->assertStatus(201);
        $this->assertEquals(60, (float) CateringEventReservation::where('catering_event_id', $e1->id)->where('status', 'reserved')->sum('quantity'));

        // Consuming deducts stock once.
        $this->postJson("/api/v1/catering-events/{$e1->id}/consume-reservations")->assertOk()->assertJsonPath('data.deducted', true);
        $this->assertEquals(40, $dish->fresh()->stock_quantity);

        $this->postJson("/api/v1/catering-events/{$e1->id}/consume-reservations")->assertOk()->assertJsonPath('data.deducted', false);
        $this->assertEquals(40, $dish->fresh()->stock_quantity);
    }

    public function test_convert_is_idempotent_and_does_not_double_deduct(): void
    {
        Sanctum::actingAs($this->admin());
        $dish = $this->dish('Biryani', 'CAT-C-1', 500, 200, 50);

        $eventId = $this->postJson('/api/v1/catering-events', [
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-03-01',
            'guests' => 50, 'menu' => [['product_id' => $dish->id, 'quantity' => 10, 'unit_price' => 500]],
            'total' => 5000,
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/catering-events/{$eventId}/convert", ['payment_method' => 'cash'])->assertStatus(201);
        $this->assertEquals(40, $dish->fresh()->stock_quantity);

        // Second convert returns the same order and does NOT deduct again.
        $second = $this->postJson("/api/v1/catering-events/{$eventId}/convert", ['payment_method' => 'cash']);
        $second->assertOk();
        $this->assertEquals(40, $dish->fresh()->stock_quantity);

        // Completing after convert also must not deduct again.
        $this->postJson("/api/v1/catering-events/{$eventId}/complete")->assertOk();
        $this->assertEquals(40, $dish->fresh()->stock_quantity);
    }

    public function test_customer_event_history_and_costing_with_recipes(): void
    {
        Sanctum::actingAs($this->admin());
        $customer = Customer::create(['name' => 'Sara', 'phone' => '+10000006002', 'business_type' => 'catering']);
        $dish = $this->dish('Karahi', 'CAT-H-1', 400, 150, 200);
        $ingredient = $this->dish('Meat', 'CAT-ING-H', 20, 800, 100);
        $this->recipe($dish, $ingredient, 5);

        $eventId = $this->postJson('/api/v1/catering-events', [
            'title' => 'Party', 'client_name' => 'Sara', 'customer_id' => $customer->id,
            'event_date' => '2027-01-15', 'guests' => 20,
            'menu' => [['product_id' => $dish->id, 'quantity' => 20]], 'total' => 8000,
        ])->assertStatus(201)->json('data.id');

        $history = $this->getJson("/api/v1/catering-events/history?customer_id={$customer->id}")
            ->assertOk()->json('data');
        $this->assertEquals(1, $history['total_events']);
        $this->assertEquals(8000, $history['lifetime_value']);

        // Ingredient cost: 20 plates / yield 10 = 2 batches × 5kg × 800 = 8000.
        $costing = $this->getJson("/api/v1/catering-events/{$eventId}/costing")->assertOk()->json('data');
        $this->assertEquals(8000, $costing['categories']['ingredient']);
        $this->assertEquals(100, $costing['categories']['packaging']); // 20 plates × 5 packaging

        // Ingredient needs explode the recipe: 2 batches × 5kg = 10kg of meat.
        $needs = collect($costing['ingredient_needs'])->firstWhere('product_id', $ingredient->id);
        $this->assertEquals(10, $needs['quantity']);
    }

    public function test_linked_venue_rental_cost_flows_into_event_costing(): void
    {
        Sanctum::actingAs($this->admin());
        $venueId = $this->postJson('/api/v1/catering-venues', [
            'name' => 'Grand Hall', 'capacity' => 400, 'rental_cost' => 7500,
        ])->assertStatus(201)->json('data.id');

        $eventId = $this->postJson('/api/v1/catering-events', [
            'title' => 'Walima', 'client_name' => 'Sara', 'event_date' => '2027-04-01',
            'guests' => 100, 'total' => 40000, 'venue_id' => $venueId,
        ])->assertStatus(201)->json('data.id');

        $costing = $this->getJson("/api/v1/catering-events/{$eventId}/costing")->assertOk()->json('data');
        $this->assertEquals(7500, $costing['venue_cost']);
        $this->assertEquals(7500, $costing['categories']['additional']);
        $this->assertEquals(7500, $costing['total_cost']);
    }

    public function test_catering_expansion_is_scoped_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/catering-venues', ['name' => 'Hall', 'capacity' => 100])->assertStatus(201);
        $this->postJson('/api/v1/catering-packages', ['name' => 'Basic', 'per_head_rate' => 300])->assertStatus(201);

        $this->getJson('/api/v1/catering-venues')->assertOk()->assertJsonCount(1, 'data');

        Setting::set('business_type', 'hotel');
        $this->getJson('/api/v1/catering-venues')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/catering-packages')->assertOk()->assertJsonCount(0, 'data');
    }
}
