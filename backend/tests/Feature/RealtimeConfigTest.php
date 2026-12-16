<?php

namespace Tests\Feature;

use App\Events\BusinessConfigChanged;
use App\Listeners\PushBusinessConfigChanged;
use App\Models\Setting;
use App\Models\User;
use App\Services\BusinessConfigService;
use App\Services\RealtimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RealtimeConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Opt in to the real publish path. RealtimeService::push() returns
        // early under the test suite unless allow_in_tests is set, so only this
        // class exercises the actual HTTP fan-out call (see config/realtime.php).
        config(['realtime.enabled' => true, 'realtime.allow_in_tests' => true]);
    }

    private static int $phoneSeq = 0;

    private function makeUser(string $role = 'admin'): User
    {
        // Deterministic unique phone — rand() on the unique `users.phone` column is
        // the same flake class that caused the CI UniqueConstraintViolation failures.
        static::$phoneSeq++;

        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $role.'@realtime.test',
            'phone' => '+10000000'.str_pad((string) static::$phoneSeq, 4, '0', STR_PAD_LEFT),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public function test_setting_change_dispatches_config_event(): void
    {
        Event::fake([BusinessConfigChanged::class]);

        Setting::set('business_type', 'retail');
        Setting::set('tax_rate', '0.05');

        Event::assertDispatched(BusinessConfigChanged::class, function (BusinessConfigChanged $e) {
            return $e->snapshot['business_type'] === 'retail';
        });
        Event::assertDispatched(BusinessConfigChanged::class, function (BusinessConfigChanged $e) {
            return $e->snapshot['tax_rate'] === 0.05;
        });
    }

    public function test_setting_change_dispatches_module_override_change(): void
    {
        Event::fake([BusinessConfigChanged::class]);

        Setting::set('business_type', 'retail');
        Setting::set('module_overrides', json_encode(['retail' => ['variants' => false]]));

        Event::assertDispatched(BusinessConfigChanged::class, function (BusinessConfigChanged $e) {
            return ($e->snapshot['active_modules']['variants'] ?? null) === false;
        });
    }

    public function test_listener_pushes_snapshot_to_fanout_server(): void
    {
        Http::fake();

        $event = new BusinessConfigChanged(['business_type' => 'bakery', 'active_modules' => ['recipes' => true]]);
        (new PushBusinessConfigChanged())->handle($event);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/publish')
                && $request['channel'] === RealtimeService::channel()
                && $request['secret'] === config('realtime.ws_secret')
                && $request['event'] === 'business.config.changed'
                && $request['data']['business_type'] === 'bakery';
        });
    }

    public function test_listener_is_noop_when_realtime_disabled(): void
    {
        Http::fake();
        config(['realtime.enabled' => false]);

        (new PushBusinessConfigChanged())->handle(new BusinessConfigChanged(['business_type' => 'bakery']));

        Http::assertNothingSent();
    }

    public function test_authorize_endpoint_returns_tenant_channel(): void
    {
        Setting::set('business_type', 'grocery');
        $user = $this->makeUser();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/realtime/authorize')
            ->assertOk()
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.channel', RealtimeService::channel())
            ->assertJsonPath('data.scope', 'grocery');
    }

    public function test_settings_snapshot_matches_public_endpoint(): void
    {
        Setting::set('business_type', 'bakery');
        Setting::set('tax_rate', '0.1');
        $user = $this->makeUser();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.business_type', 'bakery')
            ->assertJsonPath('data.tax_rate', 0.1);

        $this->assertSame(
            BusinessConfigService::snapshot()['business_type'],
            'bakery',
            'The broadcast snapshot must agree with GET /settings.'
        );
    }

    public function test_channel_is_stable_and_tenant_scoped(): void
    {
        $first = RealtimeService::channel();

        // business_type change must NOT change the channel (same tenant).
        Setting::set('business_type', 'hotel');
        $this->assertSame($first, RealtimeService::channel());
    }
}
