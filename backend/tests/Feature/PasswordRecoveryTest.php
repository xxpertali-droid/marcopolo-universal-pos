<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Functional tests for self-service password recovery:
 *   POST /api/v1/auth/forgot-password
 *   POST /api/v1/auth/reset-password
 */
class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Recovery User',
            'email' => 'recovery@example.com',
            'phone' => '+923001112233',
            'password' => Hash::make('OldPass123'),
            'role' => 'customer',
            'status' => 'active',
        ], $overrides));
    }

    /** Request a reset and return the emailed token. */
    private function requestResetToken(User $user): string
    {
        Notification::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertStatus(200);

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return (string) $token;
    }

    public function test_forgot_password_sends_reset_link_to_existing_user(): void
    {
        $user = $this->makeUser();
        $token = $this->requestResetToken($user);

        $this->assertNotSame('', $token);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_reset_link_points_at_the_spa_reset_page(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertStatus(200);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            return str_contains($url, '/reset-password?')
                && str_contains($url, 'token='.$n->token)
                && str_contains($url, 'email='.urlencode($user->email));
        });
    }

    public function test_forgot_password_does_not_reveal_whether_an_email_exists(): void
    {
        Notification::fake();

        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);
        $existing = $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->makeUser()->email]);

        $unknown->assertStatus(200)->assertJson(['success' => true]);
        $existing->assertStatus(200)->assertJson(['success' => true]);
        $this->assertSame($unknown->json('message'), $existing->json('message'));
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_forgot_password_validates_email(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/auth/forgot-password', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_reset_password_with_valid_token_changes_password_and_revokes_tokens(): void
    {
        $user = $this->makeUser();
        $oldToken = $user->createToken('existing-session')->plainTextToken;

        $token = $this->requestResetToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertStatus(200)->assertJson(['success' => true]);

        // Password changed and persisted.
        $this->assertTrue(Hash::check('NewPass456', $user->fresh()->password));

        // Old password no longer works; new password does.
        $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'OldPass123'])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'NewPass456'])
            ->assertStatus(200);

        // Every previously issued token was revoked.
        $this->withToken($oldToken)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $user = $this->makeUser();
        $this->requestResetToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'not-a-real-token',
            'email' => $user->email,
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertStatus(422)->assertJson(['success' => false]);

        $this->assertTrue(Hash::check('OldPass123', $user->fresh()->password));
    }

    public function test_reset_password_enforces_password_policy(): void
    {
        $user = $this->makeUser();
        $token = $this->requestResetToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewPass456',
            'password_confirmation' => 'Different789',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('OldPass123', $user->fresh()->password));
    }

    public function test_reset_token_is_single_use(): void
    {
        $user = $this->makeUser();
        $token = $this->requestResetToken($user);

        $payload = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ];

        $this->postJson('/api/v1/auth/reset-password', $payload)->assertStatus(200);
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertStatus(422);
    }
}
