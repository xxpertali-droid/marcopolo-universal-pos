<?php

namespace App\Services;

use App\Models\Product;

/**
 * Moving weighted-average inventory costing.
 *
 * On every purchase receipt the product's `avg_cost` becomes:
 *   (on_hand × old_avg_cost + received_qty × unit_cost) / (on_hand + received_qty)
 *
 * COGS, valuation and profitability reports use `Product::costPrice()` (the
 * weighted average when tracked, falling back to `purchase_price` for legacy
 * products that never received a tracked purchase).
 */
class WeightedAverageCostService
{
    public function applyPurchase(Product $product, float $quantity, float $unitCost): void
    {
        $qty = round($quantity, 3);
        if ($qty <= 0) {
            return;
        }

        $oldQty = max(0, (float) $product->stock_quantity);
        $oldAvg = $product->costPrice();
        $newQty = $oldQty + $qty;

        if ($newQty <= 0) {
            return;
        }

        $newAvg = (($oldQty * $oldAvg) + ($qty * max(0, $unitCost))) / $newQty;
        $product->avg_cost = round($newAvg, 4);
        $product->save();
    }
}
