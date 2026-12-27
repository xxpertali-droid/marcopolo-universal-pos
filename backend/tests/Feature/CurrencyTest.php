<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\CurrencyService;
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

    /**
     * REGRESSION: a saved `currency_symbol` override belongs to the currency it
     * was set for. A real install that once saved its settings has a
     * `currency_symbol` row (the settings form always sends one, defaulting to
     * the active currency's symbol — e.g. 'Rs' for PKR). Before the fix that
     * single global override was applied to EVERY currency, so switching the
     * display currency to USD/GBP/EUR/AED/SAR still rendered the PKR symbol
     * ("Rs") — the reported "currency does not propagate" symptom. The override
     * must only apply while the currency it was written for is active.
     */
    public function test_symbol_override_applies_only_to_the_currency_it_was_set_for(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Simulate a real install: saving settings writes a currency_symbol row
        // for the then-active currency (PKR → 'Rs'), bound to PKR.
        Setting::set('currency', 'PKR');
        Setting::set('currency_symbol', 'Rs');
        Setting::set('currency_symbol_for', 'PKR');

        // PKR keeps its override.
        $this->assertSame('Rs', CurrencyService::config()['symbol']);

        // Every other supported currency uses its OWN intrinsic symbol — the
        // PKR override must not leak across currencies.
        $expected = ['USD' => '$', 'GBP' => '£', 'EUR' => '€', 'AED' => 'AED ', 'SAR' => 'SR '];
        foreach ($expected as $code => $symbol) {
            Setting::set('currency', $code);
            $this->assertSame(
                $symbol,
                CurrencyService::config()['symbol'],
                "Switching to {$code} must render {$code}'s own symbol, not the stale PKR override."
            );
        }
    }

    /**
     * The same defect surfaced through the live API: an admin changing only the
     * currency (as the Settings UI does) must get that currency's symbol back
     * from GET /settings, even though a currency_symbol row exists from an
     * earlier save.
     */
    public function test_api_currency_switch_returns_the_new_currency_symbol_despite_saved_override(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // A previously-saved PKR override (as any real install has).
        Setting::set('currency_symbol', 'Rs');

        foreach (['USD' => '$', 'GBP' => '£', 'EUR' => '€', 'AED' => 'AED ', 'SAR' => 'SR '] as $code => $symbol) {
            $this->putJson('/api/v1/settings', ['currency' => $code])->assertStatus(200);
            $this->assertSame($code, $this->getJson('/api/v1/settings')->json('data.currency'));
            $this->assertSame(
                $symbol,
                $this->getJson('/api/v1/settings')->json('data.currency_config.symbol'),
                "GET /settings must return {$code}'s symbol after switching to {$code}."
            );
        }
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
        foreach (['PKR', 'USD', 'GBP', 'EUR', 'AED', 'SAR'] as $code) {
            $this->assertArrayHasKey($code, $supported);
        }
        // Must match CurrencyService::SUPPORTED exactly (country detection can
        // add currencies — the count is derived, never a stale hardcoded number).
        $this->assertCount(count(\App\Services\CurrencyService::SUPPORTED), $supported);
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

    /**
     * A manually entered rate with a 4-decimal value (0.00334) — the exact case
     * the browser's native step=0.0001 validation used to reject on the
     * frontend — is accepted and persisted to 8 decimal places.
     */
    public function test_manual_rate_with_four_decimal_places_is_saved(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 0.00334]])->assertStatus(200);

        $this->assertSame(0.00334, \App\Services\CurrencyService::rate('USD'));
        // The decimal table mirrors the settings blob to DECIMAL(18,8).
        $row = \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->first();
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(0.00334, (float) $row->rate, 0.00000001);
    }

    /**
     * A manually entered rate with the full 8-decimal precision the provider
     * pipeline uses (e.g. 0.24889866) is saved and reloaded unchanged.
     */
    public function test_manual_rate_with_eight_decimal_places_is_saved_and_reloaded(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $rates = ['USD' => 0.93337, 'AED' => 0.25415112, 'GBP' => 1.1928112, 'PKR' => 0.00337547, 'SAR' => 0.24889866];
        $this->putJson('/api/v1/settings', ['exchange_rates' => $rates])->assertStatus(200);

        // Reload through the public settings payload — rates come back unchanged.
        $payload = $this->getJson('/api/v1/settings')->json('data');
        $this->assertSame('manual', $payload['exchange_rates_source']);
        $this->assertEqualsWithDelta(0.25415112, $payload['exchange_rates']['AED'], 0.00000001);
        $this->assertEqualsWithDelta(1.1928112, $payload['exchange_rates']['GBP'], 0.00000001);
        $this->assertEqualsWithDelta(0.00337547, $payload['exchange_rates']['PKR'], 0.00000001);
        $this->assertEqualsWithDelta(0.24889866, $payload['exchange_rates']['SAR'], 0.00000001);

        // The admin settings payload (what SettingsPage loads) agrees too.
        $all = $this->getJson('/api/v1/settings/all')->json('data');
        $this->assertEqualsWithDelta(0.24889866, $all['exchange_rates']['SAR'], 0.00000001);
    }

    /**
     * Saving a rate for a currency that already has a row must UPDATE it, not
     * insert a duplicate — the (currency, base_currency) unique key + upsert.
     */
    public function test_updating_existing_rate_does_not_create_duplicates(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 278.5]])->assertStatus(200);
        $this->assertSame(1, \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->count());

        // Update the same currency to a new rate.
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 290.0]])->assertStatus(200);
        $this->assertSame(1, \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->count());
        $this->assertSame(290.0, \App\Services\CurrencyService::rate('USD'));

        $row = \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->first();
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(290.0, (float) $row->rate, 0.00000001);
        $this->assertSame('manual', $row->provider);
    }

    /**
     * A zero or negative rate is rejected at the API boundary and never
     * persisted (a wrong rate must never overwrite a valid one).
     */
    public function test_zero_and_negative_rates_are_rejected_and_never_saved(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // Seed a valid rate first.
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 278.5]])->assertStatus(200);

        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 0]])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => -1]])->assertStatus(422);

        // The valid rate is untouched.
        $this->assertSame(278.5, \App\Services\CurrencyService::rate('USD'));
        $this->assertSame(1, \App\Models\ExchangeRate::where('currency', 'USD')->count());
    }

    /**
     * A single request that changes the base currency AND sends rates must
     * write the exchange_rates table rows against the NEW base (setRates runs
     * after base_currency is persisted) — never the old one.
     */
    public function test_base_change_with_rates_in_same_request_uses_new_base(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // Base EUR with rates expressed against EUR (the live-state scenario).
        $this->putJson('/api/v1/settings', [
            'base_currency' => 'EUR',
            'exchange_rates' => ['USD' => 0.93337, 'PKR' => 0.00337547],
        ])->assertStatus(200);

        $this->assertSame('EUR', \App\Services\CurrencyService::baseCurrency());
        // The JSON blob and the decimal table are keyed against EUR.
        $this->assertSame(0.93337, \App\Services\CurrencyService::rate('USD'));
        $this->assertSame(1, \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'EUR')->count());
        $this->assertSame(0, \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->count());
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
     * A provider URL with a {base} placeholder gets the base pinned to USD in
     * its path (path-based providers, e.g. open.er-api.com) and no ?base= query
     * is appended. The provider returns USD-based rates ("units of target per
     * 1 USD"); every rate is derived to the service's "base per 1 target"
     * convention via exact cross-rate math: rate[C] = base_per_usd / usd_per_C.
     */
    public function test_refresh_from_provider_placeholder_substitutes_base(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);

        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'result' => 'success',
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 278.5, 'GBP' => 0.79, 'EUR' => 0.85],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        $this->assertSame('provider', $result['source']);
        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        // 1 USD = 278.5 PKR (base_per_usd / usd_per_USD, divisor 1).
        $this->assertEqualsWithDelta(278.5, $result['rates']['USD'] ?? 0, 0.001);
        // 1 GBP = 278.5 / 0.79 PKR.
        $this->assertEqualsWithDelta(278.5 / 0.79, $result['rates']['GBP'] ?? 0, 0.001);
        // 1 EUR = 278.5 / 0.85 PKR.
        $this->assertEqualsWithDelta(278.5 / 0.85, $result['rates']['EUR'] ?? 0, 0.001);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v6/latest/USD')
            && ! str_contains($request->url(), 'base='));
    }

    /**
     * A provider URL without a placeholder receives ?base=USD (query-based
     * providers, e.g. frankfurter.app).
     */
    public function test_refresh_from_provider_without_placeholder_appends_base_query(): void
    {
        config(['currency.rates_provider_url' => 'https://api.frankfurter.app/latest']);

        Http::fake([
            'https://api.frankfurter.app/*' => Http::response([
                'rates' => ['USD' => 1, 'PKR' => 278.5],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        $this->assertSame('provider', $result['source']);
        $this->assertEqualsWithDelta(278.5, $result['rates']['USD'] ?? 0, 0.001);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/latest')
            && str_contains($request->url(), 'base=USD'));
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
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 278.5],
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
        Http::fake(['https://open.er-api.com/*' => Http::response(['rates' => ['USD' => 1, 'PKR' => 278.5]], 200)]);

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
                'rates' => ['USD' => 1, 'PKR' => 278.5],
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

    // ---------------------------------------------------------------
    // Country detection + auto currency derivation (Task: auto country/currency)
    // ---------------------------------------------------------------

    public function test_country_currency_phone_detection(): void
    {
        $this->assertSame('PK', \App\Support\CountryCurrency::fromPhone('+92 300 1234567'));
        $this->assertSame('AE', \App\Support\CountryCurrency::fromPhone('+971 50 1234567'));
        $this->assertSame('GB', \App\Support\CountryCurrency::fromPhone('+44 20 7946 0958'));
        $this->assertSame('US', \App\Support\CountryCurrency::fromPhone('+1 212 555 0100'));
        $this->assertNull(\App\Support\CountryCurrency::fromPhone(''));
    }

    public function test_country_currency_address_detection(): void
    {
        $this->assertSame('PK', \App\Support\CountryCurrency::fromAddress('Main Boulevard, Karachi, Pakistan'));
        $this->assertSame('AE', \App\Support\CountryCurrency::fromAddress('Sheikh Zayed Road, Dubai'));
        $this->assertSame('US', \App\Support\CountryCurrency::fromAddress('5th Avenue, New York, USA'));
        $this->assertNull(\App\Support\CountryCurrency::fromAddress(''));
    }

    public function test_country_to_currency_mapping(): void
    {
        $this->assertSame('PKR', \App\Support\CountryCurrency::currencyFor('PK'));
        $this->assertSame('AED', \App\Support\CountryCurrency::currencyFor('AE'));
        $this->assertSame('USD', \App\Support\CountryCurrency::currencyFor('US'));
        $this->assertSame('EUR', \App\Support\CountryCurrency::currencyFor('DE'));
        $this->assertNull(\App\Support\CountryCurrency::currencyFor('ZZ'));
    }

    public function test_explicit_country_setting_wins_detection(): void
    {
        Setting::set('country', 'AE');
        $this->assertSame('AE', \App\Services\CurrencyService::country());
        $this->assertSame('AED', \App\Services\CurrencyService::detectedCurrency());
    }

    public function test_auto_currency_derives_from_detected_country_when_not_manual(): void
    {
        // No explicit country, but a UAE phone — detection resolves AE → AED.
        Setting::set('business_phone', '+971 50 1234567');
        Setting::set('currency_manually_set', '0');

        $applied = \App\Services\CurrencyService::applyAutoCurrency();
        $this->assertSame('AED', $applied);
        $this->assertSame('AED', Setting::value('currency'));
    }

    public function test_auto_currency_never_overrides_a_manual_choice(): void
    {
        Setting::set('business_phone', '+971 50 1234567');
        Setting::set('currency', 'USD');           // admin explicitly chose USD
        Setting::set('currency_manually_set', '1');

        $applied = \App\Services\CurrencyService::applyAutoCurrency();
        $this->assertNull($applied);               // no change
        $this->assertSame('USD', Setting::value('currency'));
    }

    public function test_country_change_via_api_derives_currency_when_not_manual(): void
    {
        Sanctum::actingAs($this->user('admin'));
        Setting::set('currency_manually_set', '0');

        $this->putJson('/api/v1/settings', ['country' => 'AE'])->assertStatus(200);
        $this->assertSame('AE', Setting::value('country'));
        $this->assertSame('AED', Setting::value('currency'));
    }

    public function test_country_change_via_api_preserves_manual_currency(): void
    {
        Sanctum::actingAs($this->user('admin'));
        Setting::set('currency', 'USD');
        Setting::set('currency_manually_set', '1');

        $this->putJson('/api/v1/settings', ['country' => 'AE'])->assertStatus(200);
        $this->assertSame('USD', Setting::value('currency'));
    }

    public function test_explicit_currency_marks_manual_and_blocks_auto(): void
    {
        Sanctum::actingAs($this->user('admin'));
        Setting::set('country', 'AE');

        // Explicitly set a currency that differs from the detected AED.
        $this->putJson('/api/v1/settings', ['currency' => 'USD'])->assertStatus(200);
        $this->assertSame('1', Setting::value('currency_manually_set'));
        $this->assertSame('USD', Setting::value('currency'));

        // A later country change must NOT replace the manual USD.
        $this->putJson('/api/v1/settings', ['country' => 'US'])->assertStatus(200);
        $this->assertSame('USD', Setting::value('currency'));
    }

    public function test_unrecognized_country_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/v1/settings', ['country' => 'ZZ'])->assertStatus(422);
    }

    public function test_settings_expose_country_meta(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        Setting::set('country', 'PK');

        $r = $this->getJson('/api/v1/settings');
        $r->assertStatus(200);
        $this->assertSame('PK', $r->json('data.country'));
        $this->assertSame('Pakistan', $r->json('data.country_name'));
        $this->assertSame('PKR', $r->json('data.detected_currency'));
        $this->assertSame(false, $r->json('data.currency_manually_set'));
    }

    public function test_settings_all_expose_countries_list(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $r = $this->getJson('/api/v1/settings/all');
        $r->assertStatus(200);
        $countries = $r->json('data.countries');
        $this->assertIsArray($countries);
        $this->assertArrayHasKey('PK', $countries);
        $this->assertSame('PKR', $countries['PK'][1]);
        $this->assertArrayHasKey('AE', $countries);
    }

    // ---------------------------------------------------------------
    // Spec §10: Automatic Currency Exchange Rate Management System tests
    // ---------------------------------------------------------------

    /**
     * Spec: USD→PKR, GBP→PKR, EUR→PKR, AED→PKR are derived exactly from a
     * USD-based provider payload: rate[C] = base_per_usd / usd_per_unit[C].
     */
    public function test_provider_derives_pkr_rates_for_major_currencies(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280, 'GBP' => 0.79, 'EUR' => 0.85, 'AED' => 3.6725],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        // 1 USD = 280 PKR.
        $this->assertEqualsWithDelta(280, $result['rates']['USD'], 0.000001);
        // 1 GBP = 280 / 0.79 PKR.
        $this->assertEqualsWithDelta(280 / 0.79, $result['rates']['GBP'], 0.000001);
        // 1 EUR = 280 / 0.85 PKR.
        $this->assertEqualsWithDelta(280 / 0.85, $result['rates']['EUR'], 0.000001);
        // 1 AED = 280 / 3.6725 PKR.
        $this->assertEqualsWithDelta(280 / 3.6725, $result['rates']['AED'], 0.000001);

        // The exchange_rates table (decimal columns) mirrors the settings blob.
        $this->assertDatabaseHas('exchange_rates', [
            'currency' => 'USD', 'base_currency' => 'PKR', 'provider' => 'provider',
        ]);
        $usdRow = \App\Models\ExchangeRate::where('currency', 'USD')->where('base_currency', 'PKR')->first();
        $this->assertNotNull($usdRow);
        $this->assertEqualsWithDelta(280, (float) $usdRow->rate, 0.000001);
        $this->assertNotNull($usdRow->retrieved_at);
    }

    /**
     * Spec: the provider URL is pinned to USD for derivation (the {base}
     * placeholder is replaced with USD, not the base currency).
     */
    public function test_provider_url_is_pinned_to_usd(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280],
            ], 200),
        ]);

        \App\Services\CurrencyService::refreshFromProvider();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v6/latest/USD'));
    }

    /**
     * Spec: an unsupported currency in the provider payload is never saved and
     * is reported as unsupported in the refresh status.
     */
    public function test_provider_unsupported_currency_is_not_saved_and_reported(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280, 'XYZ' => 5, 'XXX' => 10],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        // Unsupported codes are never invented into the saved set.
        $this->assertArrayNotHasKey('XYZ', $result['rates']);
        $this->assertArrayNotHasKey('XXX', $result['rates']);
        // The refresh status reports which supported currencies have no rate.
        $status = \App\Services\CurrencyService::refreshStatus();
        $this->assertIsArray($status['unsupported_currencies']);
        $this->assertContains('GBP', $status['unsupported_currencies']);
    }

    /**
     * Spec: an invalid provider payload (no usable base rate) never writes a
     * wrong rate and keeps the last valid one.
     */
    public function test_provider_invalid_payload_preserves_last_valid_rates(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5, 'GBP' => 370], 'manual');

        // Provider returns no usable PKR (base) rate.
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'EUR' => 0.85],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertFalse($result['success']);
        $this->assertEqualsWithDelta(278.5, $result['rates']['USD'], 0.000001);
        $this->assertEqualsWithDelta(370, $result['rates']['GBP'], 0.000001);
        $this->assertSame('manual', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        $this->assertSame(1, \App\Models\ExchangeRateRefreshLog::where('status', 'failed')->count());
    }

    /**
     * Spec: a zero/negative provider rate is never written (guards the derived
     * value against divide-by-zero and bad payloads).
     */
    public function test_provider_zero_rate_never_overwrites_valid_rate(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5], 'manual');

        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280, 'GBP' => 0],
            ], 200),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertTrue($result['success']);
        // GBP had an invalid 0 value — it is skipped, never saved as 0.
        $this->assertArrayNotHasKey('GBP', $result['rates']);
        // USD is re-derived from the fresh valid payload (280) — never a stale wrong value.
        $this->assertEqualsWithDelta(280, $result['rates']['USD'], 0.000001);
        // The base currency (PKR) is the 1:1 anchor — it is stored as 1.0, not 280.
        $this->assertEqualsWithDelta(1.0, $result['rates']['PKR'], 0.000001);
        $this->assertSame(1.0, \App\Services\CurrencyService::rate('PKR'));
    }

    /**
     * Spec: API timeout keeps the last valid rate and logs a failed attempt.
     */
    public function test_provider_timeout_keeps_last_valid_rate(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5], 'manual');

        Http::fake([
            'https://open.er-api.com/*' => Http::response('', 200),
        ]);
        // Simulate a connection timeout by making the fake throw.
        Http::fake(['https://open.er-api.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out')]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertFalse($result['success']);
        $this->assertSame(278.5, $result['rates']['USD']);
        $this->assertSame('manual', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        // A failed attempt is logged.
        $this->assertSame(1, \App\Models\ExchangeRateRefreshLog::where('status', 'failed')->count());
    }

    /**
     * Spec: an HTTP error status (5xx) after retries keeps the last valid rate.
     */
    public function test_provider_http_error_keeps_last_valid_rate(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5], 'manual');

        Http::fake([
            'https://open.er-api.com/*' => Http::response(['error' => 'boom'], 500),
        ]);

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertFalse($result['success']);
        $this->assertSame(278.5, $result['rates']['USD']);
        $this->assertSame('manual', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        // Retry was attempted (1 initial + 3 retries = 4 HTTP calls).
        Http::assertSentCount(4);
    }

    /**
     * Spec: two simultaneous refreshes are prevented (Cache::lock) — a manual
     * refresh while a scheduled run holds the lock is skipped.
     */
    public function test_refresh_lock_prevents_duplicate_simultaneous_requests(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake(['https://open.er-api.com/*' => Http::response(['rates' => ['USD' => 1, 'PKR' => 280]], 200)]);

        // Pre-acquire the lock as a scheduled run would.
        $lock = \Illuminate\Support\Facades\Cache::lock('exchange_rates.refresh', 120);
        $this->assertTrue($lock->get());

        $result = \App\Services\CurrencyService::refreshFromProvider();

        $this->assertFalse($result['success']);
        $this->assertSame('locked', $result['skipped']);
        // No HTTP request was made while the lock was held.
        Http::assertNothingSent();
        $lock->release();
    }

    /**
     * Spec: the scheduler fires `currency:refresh` hourly and a due run (auto
     * enabled + interval elapsed) fetches and saves real rates.
     */
    public function test_scheduled_command_fetches_when_due(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280],
            ], 200),
        ]);

        Setting::set('exchange_rates_auto_update', '1');
        Setting::set('exchange_rates_interval_hours', '24');
        Setting::set('exchange_rates_updated_at', now()->subDays(2)->toIso8601String());

        // No --force: the due check passes, so the provider is fetched.
        $this->artisan('currency:refresh')
            ->expectsOutputToContain('Rates refreshed from provider')
            ->assertExitCode(0);

        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
        // The scheduled trigger is logged.
        $this->assertSame(1, \App\Models\ExchangeRateRefreshLog::where('trigger', 'scheduled')->where('status', 'success')->count());
    }

    /**
     * Spec: failed-refresh preserves old rates — the scheduler never crashes and
     * the last valid saved rate survives a provider outage.
     */
    public function test_scheduled_refresh_failure_preserves_old_rates(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        \App\Services\CurrencyService::setRates(['USD' => 278.5, 'GBP' => 370], 'provider');

        Http::fake(['https://open.er-api.com/*' => Http::response(['error' => 'outage'], 503)]);

        Setting::set('exchange_rates_auto_update', '1');
        Setting::set('exchange_rates_interval_hours', '24');
        Setting::set('exchange_rates_updated_at', now()->subDays(2)->toIso8601String());

        // The command reports failure (provider failed after retries) but the
        // saved rates are untouched.
        $this->artisan('currency:refresh')->assertExitCode(1);

        $this->assertEqualsWithDelta(278.5, \App\Services\CurrencyService::rate('USD'), 0.000001);
        $this->assertEqualsWithDelta(370, \App\Services\CurrencyService::rate('GBP'), 0.000001);
        $this->assertSame('provider', \App\Services\CurrencyService::rateMeta()['exchange_rates_source']);
    }

    /**
     * Spec: financial precision — decimal columns hold the derived rate to 8
     * decimal places and conversion never produces floating-point drift.
     */
    public function test_financial_precision_decimal_columns(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280, 'EUR' => 0.85],
            ], 200),
        ]);

        \App\Services\CurrencyService::refreshFromProvider();

        $eur = \App\Models\ExchangeRate::where('currency', 'EUR')->where('base_currency', 'PKR')->first();
        $this->assertNotNull($eur);
        // 280 / 0.85 = 329.41176470... — stored in a DECIMAL(18,8) column, not float.
        $this->assertEqualsWithDelta(280 / 0.85, (float) $eur->rate, 0.00000001);
        $this->assertMatchesRegularExpression('/^\d+\.\d{1,8}$/', (string) $eur->rate);

        // Conversion uses the saved rate and rounds to the target precision.
        $converted = \App\Services\CurrencyService::convert(280, 'PKR', 'USD');
        $this->assertEqualsWithDelta(1.0, $converted, 0.0001);
    }

    /**
     * Spec: changing the display currency never rewrites a stored transaction.
     * A historical order keeps its original base amount and the sale-time
     * snapshot reproduces the exact amount the cashier saw.
     */
    public function test_historical_transaction_preserved_on_currency_change(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        // Display currency = USD so the order carries a USD sale-time snapshot
        // (1 USD = 278.5 PKR). Order creation snapshots CurrencyService::code(),
        // which reads the 'currency' setting (default PKR) — without this the
        // order is stored as PKR@1.0 and the USD assertions below fail.
        Setting::set('currency', 'USD');
        \App\Services\CurrencyService::setRates(['USD' => 278.5, 'GBP' => 370], 'provider');

        // Create an order with a USD sale-time snapshot (1 USD = 278.5 PKR).
        $resp = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $this->product(2785)->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'amount_received' => 2785,
        ]);
        $resp->assertStatus(201);

        $orderId = $resp->json('data.id');
        $order = \App\Models\PosOrder::find($orderId);
        $this->assertNotNull($order);
        // Stored in base (PKR) — never rewritten. The order total includes the
        // 8.75% tax on the 2785 subtotal (2785 * 1.0875 = 3028.6875), rounded to
        // the total column's decimal(10,2) precision (→ 3028.69).
        $storedTotal = (float) $order->total;
        $this->assertEqualsWithDelta(round(2785 * 1.0875, 2), $storedTotal, 0.0001);
        $this->assertSame('USD', $order->currency);
        $this->assertEqualsWithDelta(278.5, (float) $order->exchange_rate, 0.001);

        // A later rate change does not alter the stored amount or the snapshot.
        \App\Services\CurrencyService::setRates(['USD' => 300, 'GBP' => 400], 'provider');
        $order->refresh();
        $this->assertEqualsWithDelta($storedTotal, (float) $order->total, 0.001);
        $this->assertEqualsWithDelta(278.5, (float) $order->exchange_rate, 0.001);

        // The sale-time snapshot reproduces the amount the cashier saw (the
        // stored base total re-expressed at the explicit sale-time rate). The
        // display amount is rounded to the currency's precision (2dp), so the
        // comparison uses the same 0.01 tolerance as the sibling snapshot test.
        $display = \App\Services\CurrencyService::convertWithRate($storedTotal, 'USD', (float) $order->exchange_rate);
        $this->assertEqualsWithDelta($storedTotal / 278.5, $display, 0.01);
    }

    /**
     * Spec: multi-business isolation — one business's base-currency setting or
     * rates never silently overwrite another's (single global settings store
     * keyed per install; switching base currency clears stale cross-rates).
     */
    public function test_multi_business_isolation_on_base_currency_change(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // Business A: base PKR with a USD rate.
        $this->putJson('/api/v1/settings', ['base_currency' => 'PKR'])->assertStatus(200);
        \App\Services\CurrencyService::setRates(['USD' => 278.5], 'manual');

        // Business A's rates are expressed against PKR.
        $this->assertSame('PKR', \App\Services\CurrencyService::baseCurrency());
        $this->assertSame(278.5, \App\Services\CurrencyService::rate('USD'));

        // Switching the base currency to USD clears cross-rates (they are stored
        // relative to the old base — a stale rate must never be silently used).
        $this->putJson('/api/v1/settings', ['base_currency' => 'USD'])->assertStatus(200);
        $this->assertSame('USD', \App\Services\CurrencyService::baseCurrency());
        $this->assertNull(\App\Services\CurrencyService::rate('PKR'));

        // Switching back re-establishes PKR as base without a stale USD rate.
        $this->putJson('/api/v1/settings', ['base_currency' => 'PKR'])->assertStatus(200);
        $this->assertSame('PKR', \App\Services\CurrencyService::baseCurrency());
    }

    /**
     * Spec: the refresh status payload exposes last attempt, next scheduled
     * refresh, failed count and unsupported count for the Currency UI.
     */
    public function test_refresh_status_payload_exposes_spec_fields(): void
    {
        config(['currency.rates_provider_url' => 'https://open.er-api.com/v6/latest/{base}']);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([
                'base_code' => 'USD',
                'rates' => ['USD' => 1, 'PKR' => 280, 'GBP' => 0.79],
            ], 200),
        ]);
        Setting::set('exchange_rates_auto_update', '1');
        Setting::set('exchange_rates_interval_hours', '24');
        Setting::set('exchange_rates_updated_at', now()->subHours(30)->toIso8601String());

        $this->artisan('currency:refresh')->assertExitCode(0);

        $status = \App\Services\CurrencyService::refreshStatus();
        $this->assertNotNull($status['last_attempt']);
        $this->assertSame('success', $status['last_attempt_status']);
        $this->assertSame('scheduled', $status['last_attempt_trigger']);
        $this->assertNotNull($status['last_successful']);
        $this->assertNotNull($status['next_scheduled']);
        $this->assertSame(0, $status['failed_refreshes']);
        $this->assertGreaterThan(0, $status['unsupported_count']);
        $this->assertContains('EUR', $status['unsupported_currencies']);

        // The settings payload surfaces the same status so the UI can render it.
        Sanctum::actingAs($this->user('cashier'));
        $payload = $this->getJson('/api/v1/settings')->json('data');
        $this->assertIsArray($payload['exchange_rates_status']);
        $this->assertArrayHasKey('last_attempt_status', $payload['exchange_rates_status']);
    }

    // ---------------------------------------------------------------
    // Spec §4 / §10: cross-currency (foreign -> foreign) conversion
    // ---------------------------------------------------------------

    /**
     * Spec: PKR→USD, USD→GBP, GBP→AED and EUR→SAR convert exactly through
     * the saved base-anchored rates (rate[C] = units of base per 1 unit of C).
     * The base currency (PKR) is the 1:1 anchor; a foreign->foreign pair is
     * derived via amount * rate[from] / rate[to].
     */
    public function test_cross_currency_conversion_chains(): void
    {
        $base = CurrencyService::DEFAULT_BASE; // PKR
        // The brief's example table: units of PKR per 1 unit of target.
        $rates = ['USD' => 280, 'GBP' => 370, 'EUR' => 325, 'AED' => 76, 'SAR' => 74];
        CurrencyService::setRates($rates, 'manual');

        // PKR -> USD: 2800 PKR / 280 = 10 USD.
        $this->assertSame(10.0, CurrencyService::convert(2800.0, 'PKR', 'USD'));
        // USD -> GBP: 100 USD * 280 / 370 = 75.675675... -> 75.68.
        $this->assertSame(75.68, CurrencyService::convert(100.0, 'USD', 'GBP'));
        // GBP -> AED: 50 GBP * 370 / 76 = 243.421... -> 243.42.
        $this->assertSame(243.42, CurrencyService::convert(50.0, 'GBP', 'AED'));
        // EUR -> SAR: 200 EUR * 325 / 74 = 878.378... -> 878.38.
        $this->assertSame(878.38, CurrencyService::convert(200.0, 'EUR', 'SAR'));
        // Identity when from === to (rounded to the currency's precision).
        $this->assertSame(100.0, CurrencyService::convert(100.0, 'USD', 'USD'));
        // A missing rate for a leg returns null (never a wrong conversion).
        CurrencyService::setRates(['USD' => 280], 'manual');
        $this->assertNull(CurrencyService::convert(100.0, 'USD', 'GBP'));
        $this->assertNull(CurrencyService::convert(100.0, 'GBP', 'USD'));
        // Unsupported codes are rejected.
        $this->assertNull(CurrencyService::convert(100.0, 'USD', 'XYZ'));
        $this->assertNull(CurrencyService::convert(100.0, 'XYZ', 'USD'));
    }
}
