<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\BackupService;
use App\Jobs\PublishNotificationPulse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $role, ?int $branchId = null): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.rand(1000, 9999).'@notify.local',
            'phone' => '+1000'.rand(100000, 999999),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
            'branch_id' => $branchId,
        ]);
    }

    private function product(int $stock = 50, int $threshold = 1): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => $stock,
            'low_stock_threshold' => $threshold, 'is_active' => true,
        ]);
    }

    private function sale(User $cashier, Product $product, int $qty = 1): int
    {
        Sanctum::actingAs($cashier);
        return $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');
    }

    public function test_sale_creates_a_real_admin_notification(): void
    {
        $admin = $this->user('admin');
        $cashier = $this->user('cashier');
        $this->sale($cashier, $this->product());

        $notifications = UserNotification::where('user_id', $admin->id)->where('type', 'sale')->get();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('New sale', $notifications->first()->title);

        // The cashier (who made the sale) does not get a notification they don't own.
        $this->assertSame(0, UserNotification::where('user_id', $cashier->id)->count());
    }

    public function test_unread_count_and_mark_read(): void
    {
        $admin = $this->user('admin');
        $this->sale($this->user('cashier'), $this->product());

        Sanctum::actingAs($admin);
        $this->assertSame(1, $this->getJson('/api/v1/notifications/unread-count')->json('data.unread_count'));

        $id = UserNotification::where('user_id', $admin->id)->first()->id;
        $this->patchJson("/api/v1/notifications/{$id}/read")->assertStatus(200);
        $this->assertSame(0, $this->getJson('/api/v1/notifications/unread-count')->json('data.unread_count'));
    }

    public function test_mark_all_read_and_clear(): void
    {
        $admin = $this->user('admin');
        $this->sale($this->user('cashier'), $this->product());
        $this->sale($this->user('cashier'), $this->product());

        Sanctum::actingAs($admin);
        $this->assertSame(2, $this->getJson('/api/v1/notifications/unread-count')->json('data.unread_count'));
        $this->postJson('/api/v1/notifications/read-all')->assertStatus(200);
        $this->assertSame(0, $this->getJson('/api/v1/notifications/unread-count')->json('data.unread_count'));

        // Delete one, then clear the rest.
        $id = UserNotification::where('user_id', $admin->id)->first()->id;
        $this->deleteJson("/api/v1/notifications/{$id}")->assertStatus(200);
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->count());
        $this->deleteJson('/api/v1/notifications')->assertStatus(200);
        $this->assertSame(0, UserNotification::where('user_id', $admin->id)->count());
    }

    public function test_notifications_persist_and_are_listable(): void
    {
        $admin = $this->user('admin');
        $this->sale($this->user('cashier'), $this->product());

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/v1/notifications');
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.meta.total'));
        $this->assertSame('sale', $r->json('data.items.0.type'));
        $this->assertFalse($r->json('data.items.0.read'));
    }

    public function test_user_cannot_manage_another_users_notification(): void
    {
        $admin = $this->user('admin');
        $other = $this->user('admin');
        $this->sale($this->user('cashier'), $this->product());

        $id = UserNotification::where('user_id', $admin->id)->first()->id;

        Sanctum::actingAs($other);
        $this->patchJson("/api/v1/notifications/{$id}/read")->assertStatus(403);
        $this->deleteJson("/api/v1/notifications/{$id}")->assertStatus(403);
    }

    public function test_expense_creates_notification(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/expenses', [
            'category' => 'general', 'amount' => 150, 'expense_date' => '2026-11-30',
        ])->assertStatus(201);

        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'expense')->count());
    }

    public function test_payment_received_creates_notification(): void
    {
        $admin = $this->user('admin');
        // Create a customer with an outstanding balance via a credit sale.
        Sanctum::actingAs($admin);
        $customer = $this->postJson('/api/v1/customers', [
            'name' => 'Pay Customer', 'phone' => '+10009999', 'email' => 'pay@x.local', 'address' => '',
        ])->assertStatus(201);
        $customerId = $customer->json('data.id');

        $cashier = $this->user('cashier');
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $this->product()->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customerId,
        ])->assertStatus(201);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/customers/{$customerId}/payments", ['amount' => 5])->assertStatus(201);
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'payment')->count());
    }

    public function test_low_stock_notification_is_deduped(): void
    {
        $admin = $this->user('admin');
        $cashier = $this->user('cashier');
        $product = $this->product(stock: 3, threshold: 2);

        $this->sale($cashier, $product, qty: 2); // 3 -> 1 (below threshold)
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'low_stock')->count());

        $this->sale($cashier, $product, qty: 1); // 1 -> 0, still low — deduped
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'low_stock')->count());
    }

    public function test_preferences_disable_a_notification_type(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/notifications/preferences', ['sales' => false])->assertStatus(200);

        $this->sale($this->user('cashier'), $this->product());
        $this->assertSame(0, UserNotification::where('user_id', $admin->id)->where('type', 'sale')->count());

        // Other types still work.
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/expenses', [
            'category' => 'general', 'amount' => 10, 'expense_date' => '2026-11-30',
        ])->assertStatus(201);
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'expense')->count());
    }

    public function test_unauthenticated_cannot_read_notifications(): void
    {
        $this->getJson('/api/v1/notifications')->assertStatus(401);
        $this->getJson('/api/v1/notifications/unread-count')->assertStatus(401);
    }

    public function test_expiring_product_creates_admin_notification(): void
    {
        $admin = $this->user('admin');
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        Product::create([
            'category_id' => $cat->id, 'name' => 'Milk', 'sku' => 'MILK-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 5, 'purchase_price' => 2, 'stock_quantity' => 10,
            'low_stock_threshold' => 2, 'is_active' => true,
            'expiry_date' => now()->addDays(7)->toDateString(),
        ]);

        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->count());
        $n = UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->first();
        $this->assertStringContainsString('expires in 7 day(s)', $n->message);
    }

    public function test_expiry_alert_is_deduped_until_read(): void
    {
        $admin = $this->user('admin');
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        $product = Product::create([
            'category_id' => $cat->id, 'name' => 'Yogurt', 'sku' => 'YOG-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 4, 'purchase_price' => 1, 'stock_quantity' => 5,
            'low_stock_threshold' => 1, 'is_active' => true,
            'expiry_date' => now()->addDays(10)->toDateString(),
        ]);

        // Re-saving the same expiring product must not spam another alert.
        $product->update(['selling_price' => 6]);
        $product->update(['stock_quantity' => 4]);

        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->count());

        // After reading it, a later save raises a fresh (dedupe is per unread row).
        $id = UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->first()->id;
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/notifications/{$id}/read")->assertStatus(200);
        $product->update(['selling_price' => 7]);
        $this->assertSame(2, UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->count());
    }

    public function test_no_expiry_alert_when_date_is_far_or_stock_empty(): void
    {
        $admin = $this->user('admin');
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        Product::create([
            'category_id' => $cat->id, 'name' => 'Future', 'sku' => 'FUT-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 5, 'purchase_price' => 2, 'stock_quantity' => 10,
            'low_stock_threshold' => 2, 'is_active' => true,
            'expiry_date' => now()->addDays(90)->toDateString(), // well outside the 30-day window
        ]);
        // Expiring soon but zero stock -> nothing actionable -> no alert.
        Product::create([
            'category_id' => $cat->id, 'name' => 'Empty', 'sku' => 'EMP-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 5, 'purchase_price' => 2, 'stock_quantity' => 0,
            'low_stock_threshold' => 2, 'is_active' => true,
            'expiry_date' => now()->addDays(5)->toDateString(),
        ]);

        $this->assertSame(0, UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->count());
    }

    public function test_expired_stock_still_alerts(): void
    {
        $admin = $this->user('admin');
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        Product::create([
            'category_id' => $cat->id, 'name' => 'Old Stock', 'sku' => 'OLD-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 5, 'purchase_price' => 2, 'stock_quantity' => 8,
            'low_stock_threshold' => 2, 'is_active' => true,
            'expiry_date' => now()->subDays(3)->toDateString(), // already expired
        ]);

        $n = UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->first();
        $this->assertNotNull($n);
        $this->assertStringContainsString('expires expired', $n->message);
    }

    public function test_expiry_preference_disables_alert(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/notifications/preferences', ['expiry' => false])->assertStatus(200);

        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        Product::create([
            'category_id' => $cat->id, 'name' => 'Cheese', 'sku' => 'CHS-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 9, 'purchase_price' => 4, 'stock_quantity' => 6,
            'low_stock_threshold' => 1, 'is_active' => true,
            'expiry_date' => now()->addDays(4)->toDateString(),
        ]);

        $this->assertSame(0, UserNotification::where('user_id', $admin->id)->where('type', 'expiry')->count());
    }

    public function test_notification_creation_dispatches_a_realtime_pulse(): void
    {
        Queue::fake();

        $admin = $this->user('admin');
        $this->sale($this->user('cashier'), $this->product());

        // The recipient gets a content-free realtime pulse (queued, so the sale
        // request never blocks on a synchronous fan-out HTTP call).
        Queue::assertPushed(PublishNotificationPulse::class, fn ($job) => $job->userId === $admin->id);
    }

    public function test_scheduled_backup_failure_creates_a_system_alert(): void
    {
        $admin = $this->user('admin');

        $service = \Mockery::mock(BackupService::class)->makePartial();
        $service->shouldReceive('scheduleEnabled')->with('daily')->andReturn(true);
        $service->shouldReceive('create')->andThrow(new \RuntimeException('mysqldump failed'));

        $this->assertNull($service->runScheduledIfDue('daily'));

        $n = UserNotification::where('user_id', $admin->id)->where('type', 'system')->first();
        $this->assertNotNull($n);
        $this->assertStringContainsString('failed', $n->title);
    }

    public function test_scheduled_backup_success_creates_a_system_alert(): void
    {
        $admin = $this->user('admin');
        $backup = Backup::create([
            'filename' => 'sched-success-'.uniqid().'.zip', 'type' => 'daily',
            'scope' => 'full', 'size_bytes' => 100, 'status' => 'completed',
        ]);

        $service = \Mockery::mock(BackupService::class)->makePartial();
        $service->shouldReceive('scheduleEnabled')->with('daily')->andReturn(true);
        $service->shouldReceive('create')->andReturn($backup);

        $this->assertSame($backup->id, $service->runScheduledIfDue('daily')->id);

        $n = UserNotification::where('user_id', $admin->id)->where('type', 'system')->first();
        $this->assertNotNull($n);
        $this->assertStringContainsString('Backup completed', $n->title);
        $this->assertSame($backup->id, $n->data['backup_id']);
    }
}
