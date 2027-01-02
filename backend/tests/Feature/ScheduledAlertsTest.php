<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\InstallmentPlan;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\Warranty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Scheduled business alerts: overdue customer reminders + vertical alerts
 * (near-expiry batches, expiring warranties, overdue installments). Each fires
 * a real notification row for admins and dedupes on repeat runs.
 */
class ScheduledAlertsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-alert@example.com', 'phone' => '+10000009001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(?string $bt = null): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item '.substr(md5(uniqid('', true)), 0, 6), 'sku' => 'IT-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => 10,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => $bt,
        ]);
    }

    public function test_overdue_reminder_notifies_admin_once_and_dedupes(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->admin();
        $customer = Customer::create([
            'name' => 'Late Payer', 'phone' => '+10000009002',
            'balance' => 500, 'credit_due_days' => 5,
        ]);
        $customer->ledgerEntries()->create([
            'type' => 'sale', 'amount' => 500, 'balance_after' => 500,
            'description' => 'Credit sale', 'user_id' => $admin->id,
        ]);
        // Backdate the charge so the due date has lapsed.
        \DB::table('customer_ledger_entries')->where('customer_id', $customer->id)->update(['created_at' => now()->subDays(20)]);

        $this->artisan('reminders:overdue')->assertExitCode(0);
        $this->artisan('reminders:overdue')->assertExitCode(0);

        $this->assertSame(1, \App\Models\UserNotification::where('user_id', $admin->id)
            ->where('title', 'Overdue customer payment')->count());
    }

    public function test_vertical_alerts_fire_for_expiring_batch_warranty_and_installment(): void
    {
        Setting::set('business_type', 'medical');
        $admin = $this->admin();
        $product = $this->product('medical');

        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'EXP', 'quantity' => 5,
            'expiry_date' => now()->addDays(10)->toDateString(),
        ]);
        Warranty::create([
            'product_id' => $product->id, 'customer_name' => 'Warranty Buyer',
            'warranty_period_months' => 12,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addDays(15)->toDateString(),
            'status' => Warranty::ACTIVE, 'business_type' => 'medical',
        ]);
        InstallmentPlan::create([
            'plan_number' => 'INS-1', 'customer_name' => 'Buyer',
            'total_amount' => 1000, 'down_payment' => 0, 'financed_amount' => 1000,
            'months' => 6, 'interest_percent' => 0, 'monthly_installment' => 166.67,
            'start_date' => now()->subMonths(2)->toDateString(),
            'next_due_date' => now()->subDays(3)->toDateString(),
            'status' => InstallmentPlan::ACTIVE, 'business_type' => 'medical',
        ]);

        $this->artisan('alerts:vertical')->assertExitCode(0);

        $titles = \App\Models\UserNotification::where('user_id', $admin->id)->pluck('title');
        $this->assertTrue($titles->contains('Batch expiring soon'));
        $this->assertTrue($titles->contains('Warranty expiring soon'));
        $this->assertTrue($titles->contains('Installment overdue'));
    }
}
