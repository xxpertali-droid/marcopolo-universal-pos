<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Support\BusinessType;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors each seeded stock-tracked product's stock into the main branch's
 * branch_stock allocation so branch-aware POS/inventory screens show real
 * quantities. Idempotent: existing branch_stock rows are left untouched.
 */
class DemoBranchStockSeeder
{
    public function seed(): array
    {
        $branchId = (int) DB::table('branches')->orderBy('id')->value('id');
        $created = 0;
        $skipped = 0;

        foreach (array_keys(BusinessType::all()) as $type) {
            $token = DemoIngredientRecipeSeeder::TOKENS[$type] ?? DemoBranchStockSeeder::token($type);
            $products = DB::table('products')
                ->where('business_type', $type)
                ->where('tracks_stock', true)
                ->where('stock_quantity', '>', 0)
                ->whereRaw('sku REGEXP ?', ['^'.$token.'-([0-9]{4}|ING-[0-9]{3}|SVC-[0-9]{3}|PKG-[0-9]{3})$'])
                ->get(['id', 'stock_quantity']);

            foreach ($products as $p) {
                $exists = DB::table('branch_stock')
                    ->where('branch_id', $branchId)
                    ->where('product_id', $p->id)
                    ->exists();
                if ($exists) {
                    $skipped++;

                    continue;
                }
                DB::table('branch_stock')->insert([
                    'branch_id' => $branchId,
                    'product_id' => $p->id,
                    'quantity' => $p->stock_quantity,
                    'reserved_quantity' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    private static function token(string $type): string
    {
        return match ($type) {
            'retail' => 'RTL',
            'grocery' => 'GRC',
            'restaurant' => 'RST',
            'bakery' => 'BAK',
            'medical' => 'MED',
            'hotel' => 'HTL',
            'catering' => 'CAT',
            'wholesale' => 'WHL',
            'electronics' => 'ELE',
            'garments' => 'GAR',
            'general' => 'GEN',
            default => strtoupper(substr($type, 0, 3)),
        };
    }
}
