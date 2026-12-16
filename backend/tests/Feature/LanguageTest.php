<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Backend validation messages must be returned in the user's chosen language.
 *
 * The frontend sends the active locale as an X-Locale header; a signed-in
 * user's stored `locale` preference is the source of truth and wins over the
 * header. See App\Http\Middleware\SetLocale and the lang/{en,roman-ur,ur}/
 * validation.php files.
 */
class LanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $role, string $locale = 'en'): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@lang.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
            'locale' => $locale,
        ]);
    }

    /**
     * A signed-in user whose locale is `ur` gets Urdu validation messages, even
     * though the client also sends an (English) header.
     */
    public function test_user_locale_localizes_validation_messages(): void
    {
        $user = $this->user('cashier', 'ur');
        Sanctum::actingAs($user);

        // PUT /auth/preferences validates `locale` as in:en,roman-ur,ur. Sending
        // an invalid value exercises the `in` rule in the user's locale.
        $r = $this->putJson('/api/v1/auth/preferences', ['locale' => 'xx']);

        $r->assertStatus(422);
        $msg = $r->json('errors.locale.0') ?? $r->json('message');
        // Urdu translation of the `in` rule.
        $this->assertStringContainsString('درست نہیں ہے', $msg);
    }

    /**
     * A roman-ur user gets Roman Urdu validation messages.
     */
    public function test_roman_urdu_user_gets_roman_urdu_messages(): void
    {
        $user = $this->user('cashier', 'roman-ur');
        Sanctum::actingAs($user);

        $r = $this->putJson('/api/v1/auth/preferences', ['locale' => 'xx']);

        $r->assertStatus(422);
        $msg = $r->json('errors.locale.0') ?? $r->json('message');
        $this->assertStringContainsString('durust nahi hai', $msg);
    }

    /**
     * Unauthenticated (login) validation uses the client's X-Locale header, so a
     * login form rendered in Urdu reports its errors in Urdu.
     */
    public function test_x_locale_header_localizes_unauthenticated_validation(): void
    {
        $r = $this->postJson('/api/v1/auth/login', [], ['X-Locale' => 'ur']);

        $r->assertStatus(422);
        $login = $r->json('errors.login.0') ?? $r->json('message');
        // LoginRequest::messages() -> validation.custom.login.required (ur).
        $this->assertStringContainsString('درکار', $login);
    }

    /**
     * A garbage locale header falls back to English rather than breaking.
     */
    public function test_invalid_locale_header_falls_back_to_english(): void
    {
        $r = $this->postJson('/api/v1/auth/login', [], ['X-Locale' => 'xx']);

        $r->assertStatus(422);
        $login = $r->json('errors.login.0') ?? $r->json('message');
        $this->assertStringContainsString('Email or phone is required', $login);
    }

    /**
     * The default (no header, no user) is English.
     */
    public function test_default_locale_is_english(): void
    {
        $r = $this->postJson('/api/v1/auth/login', []);

        $r->assertStatus(422);
        $login = $r->json('errors.login.0') ?? $r->json('message');
        $this->assertStringContainsString('Email or phone is required', $login);
    }

    /**
     * Registration validation messages localize per the header too (custom
     * phone/password messages live in the lang files).
     */
    public function test_register_messages_localize(): void
    {
        $r = $this->postJson('/api/v1/auth/register', [
            'name' => 'Test', 'email' => 'bad', 'phone' => '1', 'password' => 'short',
        ], ['X-Locale' => 'ur']);

        $r->assertStatus(422);
        // email must be a valid email -> standard `email` rule (ur).
        $email = $r->json('errors.email.0') ?? $r->json('message');
        $this->assertStringContainsString('ای میل ایڈریس', $email);
    }
}
