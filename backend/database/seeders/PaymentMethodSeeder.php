<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    /**
     * Default tender methods a store accepts. Idempotent: existing methods are
     * updated in place, never duplicated. `is_cash` drives drawer reconciliation
     * and the sales ledger (cash settles into the drawer, everything else into
     * the bank).
     */
    public function run(): void
    {
        $methods = [
            ['name' => 'Cash', 'code' => 'cash', 'is_cash' => true],
            ['name' => 'Card', 'code' => 'card', 'is_cash' => false],
            ['name' => 'Easypaisa', 'code' => 'easypaisa', 'is_cash' => false],
            ['name' => 'JazzCash', 'code' => 'jazzcash', 'is_cash' => false],
            ['name' => 'Mobile Wallet', 'code' => 'mobile_wallet', 'is_cash' => false],
            ['name' => 'Bank Transfer', 'code' => 'bank_transfer', 'is_cash' => false],
            ['name' => 'Credit', 'code' => 'credit', 'is_cash' => false],
        ];

        foreach ($methods as $method) {
            PaymentMethod::updateOrCreate(['code' => $method['code']], [
                'name' => $method['name'],
                'is_cash' => $method['is_cash'],
                'is_active' => true,
            ]);
        }

        $this->command->info('Payment methods ready.');
    }
}
