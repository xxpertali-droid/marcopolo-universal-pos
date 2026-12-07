<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $adminEmail = env('ADMIN_EMAIL', 'admin@karachifood.com');
        $adminPassword = env('ADMIN_PASSWORD', 'admin123456');
        $adminPhone = env('ADMIN_PHONE', '+923001234567');

        $admin = \App\Models\User::updateOrCreate(
            ['email' => $adminEmail],
            [
                'name' => 'Super Admin',
                'email' => $adminEmail,
                'phone' => $adminPhone,
                'password' => \Illuminate\Support\Facades\Hash::make($adminPassword),
                'role' => 'admin',
                'status' => 'active',
            ]
        );

        $this->command->info('Admin user created/updated successfully.');
        $this->command->info('Email: ' . $adminEmail);
        $this->command->info('Password: ' . $adminPassword);
        $this->command->warn('Please change the admin password in production!');
    }
}
