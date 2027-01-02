<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SetLocaleTest extends TestCase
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
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@locale.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
            'locale' => $locale,
        ]);
    }

    public function test_english_user_gets_english_validation_message(): void
    {
        Sanctum::actingAs($this->user('admin', 'en'));

        // Posting an invalid product name (required) surfaces an English message.
        $r = $this->postJson('/api/v1/products', [
            'name' => '', 'sku' => 'X', 'category_id' => 999, 'selling_price' => 1,
        ]);
        $r->assertStatus(422);
        $message = json_encode($r->json('errors'));
        $this->assertStringContainsStringIgnoringCase('name', $message);
    }

    public function test_urdu_user_gets_urdu_validation_message(): void
    {
        Sanctum::actingAs($this->user('admin', 'ur'));

        $r = $this->postJson('/api/v1/products', [
            'name' => '', 'sku' => 'X', 'category_id' => 999, 'selling_price' => 1,
        ]);
        $r->assertStatus(422);
        $errors = $r->json('errors');
        $nameError = $errors['name'][0] ?? '';
        // Urdu script contains non-ASCII characters; English does not.
        $this->assertMatchesRegularExpression('/[^\x00-\x7F]/', $nameError);
    }

    public function test_roman_urdu_user_falls_back_to_english_messages(): void
    {
        Sanctum::actingAs($this->user('admin', 'roman-ur'));

        $r = $this->postJson('/api/v1/products', [
            'name' => '', 'sku' => 'X', 'category_id' => 999, 'selling_price' => 1,
        ]);
        $r->assertStatus(422);
        $errors = $r->json('errors');
        $nameError = $errors['name'][0] ?? '';
        // roman-ur has no separate backend lang file → English messages.
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $nameError);
    }
}
