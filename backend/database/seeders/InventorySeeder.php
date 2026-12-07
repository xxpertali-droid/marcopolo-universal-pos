<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Database\Seeder;

class InventorySeeder extends Seeder
{
    /**
     * Seed store-wise inventory for every active branch × product (idempotent).
     *
     * Each row's starting quantity mirrors the existing per-branch allocation
     * (`branch_stock`) so the new store-wise ledger agrees with what the POS
     * already shows. Rows that already exist are never overwritten — this
     * seeder only fills gaps so it is safe to re-run on live data.
     */
    public function run(): void
    {
        $branches = Branch::where('is_active', true)->get();
        if ($branches->isEmpty()) {
            $this->command->warn('No active branches; skipping inventory seed.');

            return;
        }

        $products = Product::all();
        if ($products->isEmpty()) {
            $this->command->warn('No products; skipping inventory seed.');

            return;
        }

        $created = 0;
        foreach ($branches as $branch) {
            foreach ($products as $product) {
                $allocated = BranchStock::where('branch_id', $branch->id)
                    ->where('product_id', $product->id)
                    ->value('quantity');

                $exists = Inventory::where('branch_id', $branch->id)
                    ->where('product_id', $product->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                Inventory::create([
                    'branch_id' => $branch->id,
                    'product_id' => $product->id,
                    'quantity' => max(0, (int) ($allocated ?? 0)),
                    'reserved_quantity' => 0,
                    'reorder_level' => max(0, (int) $product->low_stock_threshold),
                ]);
                $created++;
            }
        }

        $this->command->info("Inventory ready: {$created} store×product row(s) created.");
    }
}
