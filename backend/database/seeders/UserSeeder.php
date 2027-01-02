<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Concerns\ResolvesSeederCredential;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    use ResolvesSeederCredential;

    /**
     * Create the default admin and cashier accounts. Credentials come from
     * .env; production refuses to run with a missing or weak password.
     */
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'admin@marcopolo.test')],
            [
                'name' => 'Store Admin',
                'phone' => env('ADMIN_PHONE', '+15550000001'),
                'password' => Hash::make($this->seededCredential('ADMIN_PASSWORD', 'MarcoPolo#Admin1')),
                'role' => 'admin',
                'status' => 'active',
            ]
        );

        $cashier = User::updateOrCreate(
            ['email' => env('CASHIER_EMAIL', 'cashier@marcopolo.test')],
            [
                'name' => 'Maya Johnson',
                'phone' => env('CASHIER_PHONE', '+15550000002'),
                'password' => Hash::make($this->seededCredential('CASHIER_PASSWORD', 'MarcoPolo#Cash1')),
                'role' => 'cashier',
                'status' => 'active',
            ]
        );

        // Never print passwords: deployment logs/terminal scrollback are often retained.
        $this->command?->info('Admin: '.$admin->email);
        $this->command?->info('Cashier: '.$cashier->email);
    }
}
