<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\ResolvesSeederCredential;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Ensures exactly one super_owner exists (the platform owner).
 *
 * Safe / idempotent:
 *   - If a super_owner already exists, does nothing (never demotes/promotes).
 *   - Otherwise, if a user with ADMIN_EMAIL exists, it is promoted to
 *     super_owner (the first owner = the seeded admin). Promoting grants access
 *     but never removes it, and the user still passes every `role:admin` route
 *     (super_owner ranks above admin in the hierarchy).
 *   - If no ADMIN_EMAIL user exists, a new super_owner is created.
 *
 * Run standalone: `php artisan db:seed --class=SuperOwnerSeeder`
 */
class SuperOwnerSeeder extends Seeder
{
    use ResolvesSeederCredential;

    public function run(): void
    {
        if (User::where('role', 'super_owner')->exists()) {
            $this->command?->info('SuperOwnerSeeder: a super_owner already exists; nothing changed.');

            return;
        }

        $email = env('ADMIN_EMAIL', 'admin@marcopolomedia.pk');
        $user = User::where('email', $email)->first();

        if ($user) {
            $user->update(['role' => 'super_owner']);
            $this->command?->info("SuperOwnerSeeder: promoted existing admin ({$email}) to super_owner.");
        } else {
            User::create([
                'name' => 'Super Owner',
                'email' => $email,
                'phone' => env('ADMIN_PHONE', '+15550000001'),
                'password' => Hash::make($this->seededCredential('ADMIN_PASSWORD', 'MarcoPolo#Admin1')),
                'role' => 'super_owner',
                'status' => 'active',
            ]);
            $this->command?->info("SuperOwnerSeeder: created super_owner ({$email}).");
        }
    }
}
