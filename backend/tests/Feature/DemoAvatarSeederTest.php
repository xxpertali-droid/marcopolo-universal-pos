<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\Demo\DemoAccountSeeder;
use Database\Seeders\Demo\DemoEnrichmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Role-based demo staff avatars: every seeded demo account (all verticals) gets a
 * professional avatar that matches its role, the super_owner is never touched,
 * user-uploaded avatars are preserved and a rerun changes nothing.
 */
class DemoAvatarSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_demo_staff_receive_role_avatars_and_rerun_is_idempotent(): void
    {
        $super = User::create([
            'name' => 'Existing Super Owner',
            'email' => 'super-owner-'.substr(md5(uniqid('', true)), 0, 12).'@example.test',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12),
            'password' => Hash::make('OriginalSuperSecret!123'),
            'role' => 'super_owner',
            'status' => 'active',
        ]);

        (new DemoEnrichmentSeeder)->run(['accounts']);
        $first = (new DemoEnrichmentSeeder)->run(['avatars'])['avatars'];

        $this->assertGreaterThan(0, $first['applied'], 'demo accounts should receive an avatar');
        $this->assertSame(0, $first['missing_file'], 'avatar files must exist or be generated');
        $this->assertNull($super->fresh()->avatar, 'the super_owner must never be modified');

        $demoUsers = User::where('email', 'like', '%'.DemoAccountSeeder::EMAIL_DOMAIN)->get();
        $this->assertGreaterThanOrEqual(100, $demoUsers->count());
        foreach ($demoUsers as $user) {
            $this->assertNotNull($user->avatar, "{$user->email} has no avatar");
            $this->assertStringStartsWith('avatars/demo/', $user->avatar);
            $this->assertStringStartsWith('http', (string) $user->avatar_url);
            $this->assertTrue(Storage::disk('public')->exists($user->avatar),
                "avatar file for {$user->email} is missing");
        }

        // Persona-specific artwork: riders/chefs/doctors differ from each other.
        $byEmail = $demoUsers->keyBy('email');
        $this->assertNotSame(
            $byEmail['rider1.restaurant@demo.marcopolo.pk']->avatar,
            $byEmail['head.chef.restaurant@demo.marcopolo.pk']->avatar
        );
        $this->assertNotSame(
            $byEmail['doctor.medical@demo.marcopolo.pk']->avatar,
            $byEmail['rider1.restaurant@demo.marcopolo.pk']->avatar
        );

        // Second run changes nothing.
        $second = (new DemoEnrichmentSeeder)->run(['avatars'])['avatars'];
        $this->assertSame(0, $second['applied']);
        $this->assertGreaterThan(0, $second['unchanged']);

        // An avatar the account uploaded itself is preserved.
        $cashier = $byEmail['cashier1.retail@demo.marcopolo.pk'];
        $cashier->avatar = 'avatars/self-upload.jpg';
        $cashier->save();
        $third = (new DemoEnrichmentSeeder)->run(['avatars'])['avatars'];
        $this->assertGreaterThanOrEqual(1, $third['preserved']);
        $this->assertSame('avatars/self-upload.jpg', $cashier->fresh()->avatar);
    }
}
