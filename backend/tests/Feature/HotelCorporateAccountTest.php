<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelCorporateAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set('business_type', 'hotel');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-corpacct@example.com', 'phone' => '+10000007500',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function room(User $admin, string $number, string $type, float $rate): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => $type, 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');
    }

    private function account(User $admin, array $overrides = []): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-corporate-accounts', array_merge([
                'name' => 'Acme Hotels Ltd', 'contact_person' => 'Ali Raza', 'phone' => '+923001112223',
                'credit_limit' => 200000, 'payment_terms_days' => 30,
            ], $overrides))
            ->assertStatus(201)->json('data.id');
    }

    public function test_corporate_account_crud(): void
    {
        $admin = $this->admin();
        $id = $this->account($admin);

        $this->assertDatabaseHas('hotel_corporate_accounts', [
            'id' => $id, 'name' => 'Acme Hotels Ltd', 'credit_limit' => 200000,
        ]);

        // List shows it.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-corporate-accounts')
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Acme Hotels Ltd');

        // Update it.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/hotel-corporate-accounts/{$id}", ['name' => 'Acme Corp', 'credit_limit' => 350000])
            ->assertOk()
            ->assertJsonPath('data.name', 'Acme Corp')
            ->assertJsonPath('data.credit_limit', '350000.00');

        // Delete (no reservations billed → allowed).
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/hotel-corporate-accounts/{$id}")->assertOk();
        $this->assertDatabaseMissing('hotel_corporate_accounts', ['id' => $id]);
    }

    public function test_reservation_links_to_corporate_account(): void
    {
        $admin = $this->admin();
        $accountId = $this->account($admin);
        $roomId = $this->room($admin, 'CA1', 'Standard', 6000);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Corporate Guest', 'check_in' => '2026-12-10', 'check_out' => '2026-12-12',
                'corporate_account_id' => $accountId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.corporate_account_id', $accountId)
            ->assertJsonPath('data.corporate_account.name', 'Acme Hotels Ltd');

        $this->assertDatabaseHas('hotel_reservations', ['corporate_account_id' => $accountId]);
    }

    public function test_statement_aggregates_billed_and_outstanding(): void
    {
        $admin = $this->admin();
        $accountId = $this->account($admin, ['credit_limit' => 100000]);
        $roomId = $this->room($admin, 'CA2', 'Deluxe', 8000);

        // 2-night stay at 8000 = 16000 room + 15% tax (Deluxe) — the folio amount
        // holds the full stay bill; the statement derives grand_total from it.
        $resvId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Stmt Guest', 'check_in' => '2026-12-10', 'check_out' => '2026-12-12',
                'corporate_account_id' => $accountId,
            ])->assertStatus(201)->json('data.id');

        // Post a laundry charge → creates the folio lazily and adds an extra.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$resvId}/folio/items", [
                'category' => 'laundry', 'description' => 'Express laundry', 'quantity' => 2, 'rate' => 500,
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel-corporate-accounts/{$accountId}/statements")
            ->assertOk()
            ->assertJsonPath('data.summary.reservation_count', 1)
            ->assertJsonPath('data.summary.total_advance', 0)
            ->assertJsonPath('data.summary.credit_limit', 100000)
            ->assertJsonPath('data.summary.total_outstanding', 17000)
            ->assertJsonPath('data.summary.total_billed', 17000)
            ->assertJsonPath('data.summary.credit_remaining', 83000)
            ->assertJsonPath('data.reservations.0.guest_name', 'Stmt Guest');

        // A 10k advance reduces the outstanding to 9200.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel-reservations/{$resvId}/advance", ['amount' => 10000, 'type' => 'advance'])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel-corporate-accounts/{$accountId}/statements")
            ->assertOk()
            ->assertJsonPath('data.summary.total_advance', 10000)
            ->assertJsonPath('data.summary.total_outstanding', 7000);
    }

    public function test_destroy_blocked_while_reservations_are_billed(): void
    {
        $admin = $this->admin();
        $accountId = $this->account($admin);
        $roomId = $this->room($admin, 'CA3', 'Standard', 5000);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Locked Guest', 'check_in' => '2026-12-20', 'check_out' => '2026-12-21',
                'corporate_account_id' => $accountId,
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/hotel-corporate-accounts/{$accountId}")
            ->assertStatus(422);

        $this->assertDatabaseHas('hotel_corporate_accounts', ['id' => $accountId]);
    }

    public function test_corporate_account_write_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-corpacct@example.com', 'phone' => '+10000007501',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/hotel-corporate-accounts', ['name' => 'No Access Co'])
            ->assertStatus(403);
    }
}
