<?php

namespace App\Services\Wholesale;

use App\Models\BulkDiscount;
use App\Models\Customer;
use App\Models\CustomerPriceList;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\Setting;
use Carbon\Carbon;

/**
 * Wholesale pricing engine.
 *
 * Resolution order (first match wins):
 *   1. Customer price list   — a customer-specific price for the product
 *      (optionally quantity/date bounded), highest specificity first.
 *   2. Quantity price tier   — product × price level × minimum quantity,
 *      with an optional validity window.
 *   3. Bulk discount         — quantity-based percentage discount.
 *   4. Price level base      — distributor / wholesale / dealer / retail.
 *   5. Customer-group discount applied on top (unless an explicit customer
 *      price list price won).
 *
 * Every lookup is scoped to the active business type (NULL = shared), so a
 * rule created for one vertical never leaks into another.
 */
class WholesalePricingService
{
    /**
     * Resolve the unit price for a product for a customer at a quantity/date.
     */
    public function priceFor(?Customer $customer, Product $product, float $quantity = 1, ?Carbon $date = null): float
    {
        return $this->resolve($customer, $product, $quantity, $date)['unit_price'];
    }

    /**
     * Full price breakdown (unit price + the rule that produced it).
     *
     * @return array{unit_price:float, base_price:float, source:string, rule_id:?int, label:string}
     */
    public function resolve(?Customer $customer, Product $product, float $quantity = 1, ?Carbon $date = null): array
    {
        $date = ($date ?? now())->copy()->startOfDay();
        $qty = max(0.0, $quantity);
        $level = $customer?->effectivePriceLevel() ?? 'retail';
        $base = $this->basePrice($product, $level);

        // 1. Customer-specific price list.
        if ($customer) {
            $list = $this->customerPriceList($customer, $product, $qty, $date);
            if ($list) {
                $price = $list->unit_price !== null
                    ? (float) $list->unit_price
                    : round($base * (1 - min((float) ($list->discount_percent ?? 0), 100) / 100), 2);

                // An explicit customer price is final; only a percentage list
                // still lets the customer-group discount stack.
                if ($list->unit_price === null) {
                    $price = $this->applyGroupDiscount($price, $customer);
                }

                return [
                    'unit_price' => max(0, round($price, 2)),
                    'base_price' => round($base, 2),
                    'source' => 'customer_price_list',
                    'rule_id' => $list->id,
                    'label' => 'Customer price list',
                ];
            }
        }

        // 2. Quantity tier.
        $tier = $this->tierFor($product, $level, $qty, $date);
        if ($tier) {
            $price = $tier->unit_price !== null
                ? (float) $tier->unit_price
                : round($base * (1 - min((float) ($tier->discount_percent ?? 0), 100) / 100), 2);
            $price = $this->applyGroupDiscount($price, $customer);

            return [
                'unit_price' => max(0, round($price, 2)),
                'base_price' => round($base, 2),
                'source' => 'quantity_tier',
                'rule_id' => $tier->id,
                'label' => 'Quantity tier ('.$tier->min_quantity.'+)',
            ];
        }

        // 3. Bulk discount.
        $bulk = $this->bulkDiscountFor($product, $qty, $date);
        if ($bulk) {
            $price = round($base * (1 - min((float) $bulk->discount_percent, 100) / 100), 2);
            $price = $this->applyGroupDiscount($price, $customer);

            return [
                'unit_price' => max(0, round($price, 2)),
                'base_price' => round($base, 2),
                'source' => 'bulk_discount',
                'rule_id' => $bulk->id,
                'label' => 'Bulk discount '.$bulk->name,
            ];
        }

        // 4. Price-level base.
        $price = $this->applyGroupDiscount($base, $customer);

        return [
            'unit_price' => max(0, round($price, 2)),
            'base_price' => round($base, 2),
            'source' => 'price_level',
            'rule_id' => null,
            'label' => ucfirst($level).' price',
        ];
    }

    /**
     * Base price for a price level.
     */
    public function basePrice(Product $product, string $level): float
    {
        $selling = (float) $product->selling_price;

        if ($level === 'distributor') {
            $dist = (float) $product->distributor_price;
            if ($dist > 0) {
                return $dist;
            }
            $wholesale = (float) $product->wholesale_price;

            return $wholesale > 0 ? $wholesale : $selling;
        }

        if (in_array($level, ['wholesale', 'dealer'], true)) {
            $wholesale = (float) $product->wholesale_price;

            return $wholesale > 0 ? $wholesale : $selling;
        }

        return $selling;
    }

    private function applyGroupDiscount(float $price, ?Customer $customer): float
    {
        $groupDiscount = (float) ($customer?->group?->discount_percent ?? 0);

        return $groupDiscount > 0
            ? round($price * (1 - min($groupDiscount, 100) / 100), 2)
            : $price;
    }

    private function customerPriceList(Customer $customer, Product $product, float $qty, Carbon $date): ?CustomerPriceList
    {
        return CustomerPriceList::where('customer_id', $customer->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('product_id', $product->id)->orWhereNull('product_id'))
            ->where('min_quantity', '<=', $qty)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date->toDateString()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date->toDateString()))
            ->orderByRaw('product_id is null')
            ->orderByDesc('min_quantity')
            ->orderByDesc('valid_from')
            ->first();
    }

    private function tierFor(Product $product, string $level, float $qty, Carbon $date): ?ProductPriceTier
    {
        return ProductPriceTier::where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->where(fn ($q) => $q->where('product_id', $product->id)->orWhereNull('product_id'))
            ->where(fn ($q) => $q->whereNull('price_level')->orWhere('price_level', $level)->orWhere('price_level', 'all'))
            ->where('min_quantity', '<=', $qty)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date->toDateString()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date->toDateString()))
            ->orderByRaw('product_id is null')
            ->orderByRaw('price_level is null')
            ->orderByDesc('min_quantity')
            ->first();
    }

    private function bulkDiscountFor(Product $product, float $qty, Carbon $date): ?BulkDiscount
    {
        return BulkDiscount::where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->where(fn ($q) => $q->where('product_id', $product->id)->orWhereNull('product_id'))
            ->where('min_quantity', '<=', $qty)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date->toDateString()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date->toDateString()))
            ->orderByRaw('product_id is null')
            ->orderByDesc('min_quantity')
            ->orderByDesc('discount_percent')
            ->first();
    }
}
