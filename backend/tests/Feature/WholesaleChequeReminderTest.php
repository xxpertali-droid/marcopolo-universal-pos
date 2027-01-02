<?php

namespace Tests\Feature;

use App\Models\Cheque;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wholesale cheque reminders: pending cheques split into overdue / due-soon /
 * upcoming, business-scoped, with direction-aware totals.
 */
class WholesaleChequeReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'wholesale');
        Setting::flushMemo();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-cheque@example.com', 'phone' => '+10000005061',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
            'business_type' => 'wholesale',
        ]);
    }

    private function cheque(array $attrs = []): Cheque
    {
        return Cheque::create(array_merge([
            'direction' => 'received', 'bank' => 'Meezan', 'number' => 'CHQ-'.uniqid(),
            'amount' => 5000, 'status' => 'pending', 'due_date' => now()->toDateString(),
            'business_type' => 'wholesale',
        ], $attrs));
    }

    public function test_cheque_reminders_split_pending_cheques_by_urgency(): void
    {
        Sanctum::actingAs($this->admin());
        $overdue = $this->cheque(['due_date' => now()->subDays(3)->toDateString(), 'amount' => 1000]);
        $dueSoon = $this->cheque(['due_date' => now()->addDays(3)->toDateString(), 'amount' => 2000]);
        $upcoming = $this->cheque(['due_date' => now()->addDays(30)->toDateString(), 'amount' => 3000]);
        // Non-pending cheques never surface in reminders.
        $this->cheque(['status' => 'cleared', 'due_date' => now()->subDay()->toDateString()]);
        $this->cheque(['status' => 'bounced', 'due_date' => now()->subDay()->toDateString()]);
        // Another vertical's pending cheque is excluded.
        $this->cheque(['business_type' => 'retail', 'due_date' => now()->subDay()->toDateString()]);

        $res = $this->getJson('/api/v1/wholesale/reports/cheque-reminders?days=7')->assertOk();

        $this->assertEquals(1, $res->json('data.totals.overdue_count'));
        $this->assertEquals(1000, $res->json('data.totals.overdue_amount'));
        $this->assertEquals(1, $res->json('data.totals.due_soon_count'));
        $this->assertEquals(2000, $res->json('data.totals.due_soon_amount'));
        $this->assertEquals($overdue->id, $res->json('data.overdue.0.id'));
        $this->assertEquals($dueSoon->id, $res->json('data.due_soon.0.id'));
        $this->assertEquals($upcoming->id, $res->json('data.upcoming.0.id'));
        // overdue is 3 days past due → negative days_until_due.
        $this->assertEquals(-3, $res->json('data.overdue.0.days_until_due'));
    }

    public function test_cheque_reminders_empty_when_no_pending(): void
    {
        Sanctum::actingAs($this->admin());
        $this->cheque(['status' => 'cleared']);

        $this->getJson('/api/v1/wholesale/reports/cheque-reminders')->assertOk()
            ->assertJsonPath('data.totals.overdue_count', 0)
            ->assertJsonPath('data.totals.due_soon_count', 0);
    }
}
