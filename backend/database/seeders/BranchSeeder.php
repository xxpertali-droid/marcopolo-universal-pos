<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

class BranchSeeder extends Seeder
{
    /**
     * Create a default "Main Branch" when none exists, attach users that have
     * not yet been assigned to a branch, attribute legacy (branch-less) orders
     * to it, and seed its inventory with the current global stock (idempotent).
     */
    public function run(): void
    {
        $main = Branch::firstOrCreate(
            ['code' => 'MAIN'],
            [
                'name' => 'Main Branch',
                'address' => 'Head Office',
                'phone' => null,
                'is_active' => true,
            ]
        );

        $assigned = User::whereNull('branch_id')->update(['branch_id' => $main->id]);

        // Legacy orders placed before branches existed belong to the main branch.
        $tagged = PosOrder::whereNull('branch_id')->update(['branch_id' => $main->id]);

        // Seed the main branch with the current on-hand stock so its inventory
        // view and sales validation reflect reality.
        foreach (Product::all() as $product) {
            BranchStock::firstOrCreate(
                ['branch_id' => $main->id, 'product_id' => $product->id],
                ['quantity' => max(0, (int) $product->stock_quantity)]
            );
        }

        $this->command->info("Default branch ready (id {$main->id}); assigned {$assigned} user(s), tagged {$tagged} order(s).");
    }
}

