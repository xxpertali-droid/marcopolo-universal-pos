<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Settings are cached (Setting::value); clear so tests are isolated.
        Cache::flush();
        // No provider by default — tests opt in explicitly so a URL in .env
        // cannot leak between tests.
        config(['currency.rates_provider_url' => null]);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@currency.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(float $price = 10.00): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3, 'stock_quantity' => 50, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_settings_return_pkr_config_by_default(): void
    {
        Sanctum::actingAs($this->user('cashier'));

        $r = $this->getJson('/api/v1/settings');
        $r->assertStatus(200);
        $this->assertSame('PKR', $r->json('data.currency'));
        $this->assertSame('PKR', $r->json('data.currency_config.code'));
        $this->assertSame('Rs', $r->json('data.currency_config.symbol'));
        $this->assertSame('en-PK', $r->json('data.currency_config.locale'));
    }

    public function test_admin_can_set_a_supported_currency(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->putJson('/api/v1/settings', ['currency' => 'USD'])->assertStatus(200);
        $this->assertSame('USD', Setting::value('currency'));

        Sanctum::actingAs($this->user('cashier'));
        $this->assertSame('USD', $this->getJson('/api/v1/settings')->json('data.currency'));
        $this->assertSame('$', $this->getJson('/api/v1/settings')->json('data.currency_config.symbol'));
    }

    public function test_invalid_currency_code_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['currency' => 'XYZ'])->assertStatus(422);
    }

    public function test_all_settings_expose_supported_currencies(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $r = $this->getJson('/api/v1/settings/all');
        $r->assertStatus(200);
        $supported = $r->json('data.supported_currencies');
        // The full set the backend accepts — must match the frontend currency
        // list exactly so a currency chosen here is always formatable there.
        foreach (['PKR', 'USD', 'GBP', 'EUR', 'AED', 'SAR', 'INR', 'CNY', 'JPY', 'AUD', 'CAD', 'TRY', 'BDT'] as $code) {
            $this->assertArrayHasKey($code, $supported);
        }
        $this->assertCount(13, $supported);
        // Every supported currency carries the display metadata the frontend
        // needs to format amounts (symbol, precision, locale, position).
        foreach ($supported as $code => $meta) {
            $this->assertArrayHasKey('symbol', $meta);
            $this->assertArrayHasKey('precision', $meta);
            $this->assertArrayHasKey('locale', $meta);
            $this->assertArrayHasKey('position', $meta);
        }
    }

    /**
     * Changing the display currency must NOT rewrite stored monetary values:
     * a sale recorded under PKR keeps its numeric total after a switch to USD.
     */
    public function test_currency_change_preserves_stored_transaction_values(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 10.00);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $before = \App\Models\PosOrder::find($orderId)->total;

        // Switch the display currency to USD (admin) — stored values unchanged.
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['currency' => 'USD'])->assertStatus(200);

        $after = \App\Models\PosOrder::find($orderId)->total;
        $this->assertSame($before, $after);
        $this->assertSame('USD', Setting::value('currency'));
    }

    public function test_base_currency_defaults_to_pkr(): void
    {
        $this->assertSame('PKR', \App\Services\CurrencyService::baseCurrency());
        Sanctum::actingAs($this->user('cashier'));
        $this->assertSame('PKR', $this->getJson('/api/v1/settings')->json('data.base_currency'));
    }

    public function test_admin_can_set_base_currency(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['base_currency' => 'USD'])->assertStatus(200);
        $this->assertSame('USD', \App\Services\CurrencyService::baseCurrency());
        $this->assertSame('USD', $this->getJson('/api/v1/settings')->json('data.base_currency'));
    }

    public function test_exchange_rates_can_be_configured_and_convert_amounts(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // Base PKR: 1 USD = 278.5 PKR, 1 AED = 75.8 PKR.
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 278.5, 'AED' => 75.8]])->assertStatus(200);

        $this->assertSame(278.5, \App\Services\CurrencyService::rate('USD'));
        // 557 PKR / 278.5 = 2.0 USD (real numerical conversion).
        $this->assertSame(2.0, \App\Services\CurrencyService::convert(557.0, 'PKR', 'USD'));
        // Identity when from === to.
        $this->assertSame(557.0, \App\Services\CurrencyService::convert(557.0, 'PKR', 'PKR'));
        // Converted amounts are surfaced through the settings payload.
        $this->assertSame(278.5, $this->getJson('/api/v1/settings')->json('data.exchange_rates.USD'));
        $this->assertSame('manual', $this->getJson('/api/v1/settings')->json('data.exchange_rates_source'));
    }

    public function test_missing_rate_returns_null_not_a_wrong_conversion(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => []])->assertStatus(200);
        $this->assertNull(\App\Services\CurrencyService::convert(100.0, 'PKR', 'USD'));
    }

    public function test_invalid_exchange_rate_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => -5]])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['base_currency' => 'XYZ'])->assertStatus(422);
    }

    public function test_refresh_without_provider_keeps_last_valid_rate(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 278.5]])->assertStatus(200);
        config(['currency.rates_provider_url' => null]);

        $result = \App\Services\CurrencyService::refreshFromProvider();
        $this->assertFalse($result['success']);
        // Last successfully saved rate is preserved — never silently wrong.
        $this->assertSame(278.5, $result['rates']['USD'] ?? null);
        $this->assertSame('manual', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
    }

    /**
     * A provider URL with a {base} placeholder gets the base substituted into
     * its path (path-based providers, e.g. open.er-api.com) and no ?base= query
     * is appended; returned "target per 1 base" rates are inverted to the
     * service's "base per 1 target" convention.
     */
    public function test_refresh_from_provider_placeholder_substitutes_base(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);

        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'PKR',
                'rates' => ['PKR' => 1, 'USD' => 0.0036, 'GBP' => 0.00285],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        $this->assertSame('provider', $result['source']);
        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        // 1 USD = 278.5 PKR when the provider reports 0.0036 USD per 1 PKR.
        $this->assertEqualsWithDelta(1 / 0.0036, $result['rates']['USD'] ?? 0, 0.001);
        $this->assertEqualsWithDelta(1 / 0.00285, $result['rates']['GBP'] ?? 0, 0.001);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v6/latest/PKR')
            && ! str_contains($request->url(), 'base='));
    }

    /**
     * A provider URL without a placeholder receives ?base=<code> (query-based
     * providers, e.g. frankfurter.app).
     */
    public function test_refresh_from_provider_without_placeholder_appends_base_query(): void
    {
        config(['currency.rates_provider_url' => 'https://api.frankfurter.app/latest']);

        Http::fake([
            'https://api.frankfurter.app/*' => Http::response([
                'rates' => ['PKR' => 1, 'USD' => 0.0036],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        $this->assertSame('provider', $result['source']);
        $this->assertEqualsWithDelta(1 / 0.0036, $result['rates']['USD'] ?? 0, 0.001);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/latest')
            && str_contains($request->url(), 'base=PKR'));
    }

    /**
     * A provider failure must never drop the last valid rate or the source.
     */
    public function test_refresh_from_provider_failure_keeps_last_valid_rate(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5], 'manual');

        Http::fake(['https://open.er-api.com/*' => Http::response(['error' => 'boom'], 500)]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertFalse($result['success']);
        $this->assertSame(278.5, $result['rates']['USD'] ?? null);
        $this->assertSame('manual', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
    }

    /**
     * A sale records the display currency + the exchange rate in force at the
     * moment of sale, and exposes the total re-expressed in that currency.
     */
    public function test_order_snapshots_the_display_currency_and_rate(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', [
            'currency' => 'USD',
            'exchange_rates' => ['USD' => 278.5],
        ])->assertStatus(200);

        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 557.0);

        $resp = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $order = \App\Models\PosOrder::find($resp->json('data.id'));
        $this->assertSame('USD', $order->currency);
        $this->assertSame(278.5, (float) $order->exchange_rate);
        // total = 557 + 8.75% = 605.74; display = 605.74 / 278.5.
        $this->assertEqualsWithDelta(605.74 / 278.5, (float) $order->displayTotal(), 0.01);
        // Exposed on the store payload as well.
        $this->assertSame('USD', $resp->json('data.currency'));
        $this->assertNotNull($resp->json('data.display_total'));
    }

    /**
     * A later rate change must never rewrite the stored base total, must not
     * alter the sale-time snapshot, and a refund must respect the ORIGINAL
     * (base) transaction values regardless of the new rate.
     */
    public function test_order_snapshot_survives_a_later_rate_change(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', [
            'currency' => 'USD',
            'exchange_rates' => ['USD' => 278.5],
        ])->assertStatus(200);

        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 557.0);
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $order = \App\Models\PosOrder::find($orderId);
        $baseTotal = (float) $order->total;
        $snapRate = (float) $order->exchange_rate;

        // Change the rate well after the sale.
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 290.0]])->assertStatus(200);

        $order->refresh();
        $this->assertSame($baseTotal, (float) $order->total);          // stored value untouched
        $this->assertSame($snapRate, (float) $order->exchange_rate);   // snapshot preserved
        $this->assertSame('USD', $order->currency);
        // Refund reverses the ORIGINAL base total (not a re-converted amount).
        // Refunds are admin-only.
        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/orders/{$orderId}/refund", ['reason' => 'test'])->assertStatus(200);
        $this->assertSame('refunded', \App\Models\PosOrder::find($orderId)->status);
    }

    /**
     * When the display currency has NO configured rate it is rendered as the
     * base currency (formatMoney fallback), so the snapshot must record the
     * base at 1:1 — a foreign input is never silently reinterpreted as base.
     */
    public function test_order_without_rate_snapshots_base_currency(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', [
            'currency' => 'USD', // display USD, but no rate saved
            'exchange_rates' => [],
        ])->assertStatus(200);

        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 557.0);
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $order = \App\Models\PosOrder::find($orderId);
        $this->assertSame('PKR', $order->currency);       // base currency fallback
        $this->assertSame(1.0, (float) $order->exchange_rate);
        $this->assertEqualsWithDelta((float) $order->total, (float) $order->displayTotal(), 0.01);
    }

    /**
     * CurrencyService::convertWithRate reproduces an amount using an explicit
     * (sale-time) rate and never returns a wrong conversion.
     */
    public function test_convert_with_rate_uses_the_explicit_rate(): void
    {
        $this->assertSame(2.0, \App\Services\CurrencyService::convertWithRate(557.0, 'USD', 278.5));
        $this->assertSame(557.0, \App\Services\CurrencyService::convertWithRate(557.0, 'PKR', null));
        $this->assertNull(\App\Services\CurrencyService::convertWithRate(557.0, 'XYZ', 278.5));
    }

    public function test_auto_refresh_is_disabled_by_default(): void
    {
        $result = \App\Services\CurrencyService::runAutoRefreshIfDue();

        $this->assertFalse($result['success']);
        $this->assertSame('disabled', $result['skipped']);
    }

    /**
     * An admin enables automatic refresh with a 1h interval; the last refresh is
     * old, so a due run actually fetches from the provider and saves the rates.
     */
    public function test_auto_refresh_fetches_when_enabled_and_due(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'PKR',
                'rates' => ['PKR' => 1, 'USD' => 0.0036],
            ], 200),
        ]);

        Setting::set('exchange_rates_auto_update', '1');
        Setting::set('exchange_rates_interval_hours', '1');
        // Last refresh > 1h ago so the due check passes.
        Setting::set('exchange_rates_updated_at', now()->subHours(2)->toIso8601String());

        $result = \App\Services\CurrencyService::runAutoRefreshIfDue();

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('skipped', $result);
        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
    }

    /**
     * A due run within the configured interval is a no-op — the scheduler may
     * fire hourly but must never hammer the provider.
     */
    public function test_auto_refresh_skips_when_within_interval(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake(['https://open.er-api.com/*' => Http::response(['rates' => ['PKR' => 1, 'USD' => 0.0036]], 200)]);

        Setting::set('exchange_rates_auto_update', '1');
        Setting::set('exchange_rates_interval_hours', '24');
        // Refreshed 1h ago — well within the 24h window.
        Setting::set('exchange_rates_updated_at', now()->subHour()->toIso8601String());

        $result = \App\Services\CurrencyService::runAutoRefreshIfDue();

        $this->assertFalse($result['success']);
        $this->assertSame('not_due', $result['skipped']);
        Http::assertNothingSent();
    }

    public function test_auto_refresh_interval_is_clamped(): void
    {
        Setting::set('exchange_rates_interval_hours', '1000');
        $this->assertSame(168, \App\Services\CurrencyService::autoRefreshIntervalHours());

        Setting::set('exchange_rates_interval_hours', '0');
        $this->assertSame(1, \App\Services\CurrencyService::autoRefreshIntervalHours());
    }

    /**
     * The auto-refresh settings are admin-writable and surfaced through the
     * settings payloads so the Currency UI can render them.
     */
    public function test_admin_can_configure_auto_refresh_settings(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->putJson('/api/v1/settings', [
            'exchange_rates_auto_update' => true,
            'exchange_rates_interval_hours' => 6,
        ])->assertStatus(200);

        $this->assertSame('1', Setting::value('exchange_rates_auto_update'));
        $this->assertSame('6', Setting::value('exchange_rates_interval_hours'));

        $payload = $this->getJson('/api/v1/settings')->json('data');
        $this->assertTrue($payload['exchange_rates_auto_update']);
        $this->assertSame(6, $payload['exchange_rates_interval_hours']);
        // The provider URL is surfaced from config (empty when no provider is
        // configured, as in the test setup).
        $this->assertSame('', $payload['exchange_rates_provider_url']);

        // Invalid interval is rejected.
        $this->putJson('/api/v1/settings', ['exchange_rates_interval_hours' => 0])->assertStatus(422);
    }

    /**
     * The `currency:refresh` command (scheduled hourly) is idempotent: without
     * --force it is a no-op when auto-update is disabled, and with --force it
     * refreshes immediately even when the auto-refresh is not enabled.
     */
    public function test_currency_refresh_command_force_refreshes_immediately(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'result' => 'success',
                'rates' => ['PKR' => 1, 'USD' => 0.0036],
            ], 200),
        ]);

        // Auto-update is disabled, but --force bypasses the schedule check.
        $this->artisan('currency:refresh', ['--force' => true])
            ->expectsOutputToContain('Rates refreshed from provider')
            ->assertExitCode(0);

        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
    }

    /**
     * Without --force and with auto-update disabled the command is a no-op
     * (exit 0 — not a failure) and never calls the provider.
     */
    public function test_currency_refresh_command_skips_when_disabled(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake();

        $this->artisan('currency:refresh')
            ->expectsOutputToContain('Automatic exchange-rate refresh is disabled')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }
}
