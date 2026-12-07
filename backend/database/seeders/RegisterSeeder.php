<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Register;
use Illuminate\Database\Seeder;

class RegisterSeeder extends Seeder
{
    /**
     * Create one physical register per active branch (idempotent). A register
     * is the hardware; cashiers open it for shifts. Existing registers are
     * left untouched.
     */
    public function run(): void
    {
        foreach (Branch::where('is_active', true)->get() as $branch) {
            Register::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => $branch->name.' — Main Register'],
                ['code' => strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $branch->code ?? 'BR'), 0, 6)).'-R1', 'is_active' => true]
            );
        }

        $this->command->info('Registers ready.');
    }
}
