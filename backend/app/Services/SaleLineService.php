<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\ModifierOption;
use App\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * Shared sale-line resolution used by both the counter checkout (OrderController)
 * and the restaurant open-order flow (RestaurantOrderController).
 *
 * Owns the rules that must agree across every place a line is priced:
 *   - effective unit price (customer price level / variant / weighable / unit)
 *   - menu modifier resolution (a selected option belongs to an attached group,
 *     required-group and selection caps hold)
 *   - business-type ownership (a sale can only include the active business's
 *     products)
 *
 * Kept free of HTTP so it is unit-testable and reusable.
 */
class SaleLineService
{
    /**
     * Validate and resolve the menu modifiers chosen on a sale line.
     *
     * Each selected option must belong to a modifier group attached to the
     * product, and the group's selection rules (required, min/max) must hold.
     *
     * @return array<int, array{group_id:int,option_id:int,group_name:string,option_name:string,extra_price:float,quantity:float}>
     */
    public function resolveLineModifiers(array $line, Product $product): array
    {
        $product->loadMissing('modifierGroups.options');

        // No groups attached to the product -> nothing to validate.
        if ($product->modifierGroups->isEmpty()) {
            return [];
        }

        $selected = $line['modifiers'] ?? [];
        $optionIds = collect($selected)->pluck('option_id')->filter()->unique();
        $options = $optionIds->isNotEmpty()
            ? ModifierOption::with('group')->whereIn('id', $optionIds)->get()->keyBy('id')
            : collect();

        $resolved = [];
        $groupCounts = [];

        foreach ($selected as $sel) {
            $option = $options->get($sel['option_id'] ?? null);
            if (! $option || ! $option->is_active || ! $option->group || ! $option->group->is_active) {
                throw ValidationException::withMessages([
                    'items' => 'A selected modifier is no longer available.',
                ]);
            }
            if (! $product->modifierGroups->contains('id', $option->modifier_group_id)) {
                throw ValidationException::withMessages([
                    'items' => "Modifier \"{$option->name}\" is not available for \"{$product->name}\".",
                ]);
            }

            $qty = (float) ($sel['quantity'] ?? 1);
            $groupCounts[$option->modifier_group_id] = ($groupCounts[$option->modifier_group_id] ?? 0) + 1;
            $resolved[] = [
                'group_id' => $option->modifier_group_id,
                'option_id' => $option->id,
                'group_name' => $option->group->name,
                'option_name' => $option->name,
                'extra_price' => round((float) $option->extra_price * $qty, 2),
                'quantity' => $qty,
            ];
        }

        foreach ($product->modifierGroups as $group) {
            $count = $groupCounts[$group->id] ?? 0;
            $min = $group->is_required ? max(1, (int) $group->min_selections) : (int) $group->min_selections;
            if ($count < $min) {
                throw ValidationException::withMessages([
                    'items' => "Select at least one option for \"{$group->name}\".",
                ]);
            }
            if ($group->max_selections !== null && $count > (int) $group->max_selections) {
                throw ValidationException::withMessages([
                    'items' => "Select at most {$group->max_selections} option(s) for \"{$group->name}\".",
                ]);
            }
        }

        return $resolved;
    }

    /**
     * Resolve the effective unit price and base-unit quantity for a sale line.
     *
     * Three line shapes are supported (all optional):
     *   - `weight` / `weight_value` (+ optional `weight_unit`) → loose/weighable
     *     sale, normalised to the product's base unit (kg / g / L / ml).
     *   - `product_unit_id` → multi-unit sale (unit price × quantity, base =
     *     quantity × conversion).
     *   - neither → variant price override or the product's selling price.
     *
     * The invariant line_total === unit_price × quantity (base units) always holds.
     *
     * @return array{unit_price:float,quantity:float,line_total:float,weight_kg:?float,weight_value:?float,weight_unit:?string,product_unit_id:?int,unit_quantity:?float}
     */
    public function linePricing(array $line, Product $product, $variants = null, ?Customer $customer = null): array
    {
        // The base price is the customer's price level (Retail/Wholesale/Dealer)
        // when one is billed, otherwise the product's selling price.
        $basePrice = $customer ? $customer->priceFor($product) : (float) $product->selling_price;

        // Product-level discount (Retail / Grocery).
        if ((\App\Support\BusinessType::activeFlagEnabled('discounts_enabled')
                || \App\Models\Setting::activeBusinessType() === \App\Support\BusinessType::GROCERY)
            && (float) $product->discount_percent > 0) {
            $basePrice = round($basePrice * (1 - min((float) $product->discount_percent, 100) / 100), 2);
        }

        $unitConversion = app(\App\Services\UnitConversionService::class);
        $productBaseUnit = $unitConversion->unitKeyFromProduct($product);

        // 1. Loose / weighable sale — weight takes priority.
        $rawWeight = $line['weight'] ?? $line['weight_value'] ?? null;
        if ($rawWeight !== null && (float) $rawWeight > 0) {
            $weightValue = (float) $rawWeight;
            $weightUnit = $unitConversion->normalizeKey($line['weight_unit'] ?? 'kg') ?: 'kg';
            $weightInBase = $weightUnit === $productBaseUnit
                ? $weightValue
                : $unitConversion->convert($weightValue, $weightUnit, $productBaseUnit);
            $fixedPrice = isset($line['fixed_price']) && (float) $line['fixed_price'] > 0
                ? (float) $line['fixed_price']
                : null;
            $lineTotal = $fixedPrice ?? round($basePrice * $weightInBase, 2);

            return [
                'unit_price' => $fixedPrice !== null && $weightInBase > 0
                    ? round($fixedPrice / $weightInBase, 2)
                    : $basePrice,
                'quantity' => round($weightInBase, 3),
                'line_total' => round($lineTotal, 2),
                'weight_kg' => $productBaseUnit === 'kg'
                    ? round($weightInBase, 3)
                    : round($unitConversion->convert($weightInBase, $productBaseUnit, 'kg'), 3),
                'weight_value' => round($weightValue, 3),
                'weight_unit' => $weightUnit,
                'product_unit_id' => null,
                'unit_quantity' => null,
            ];
        }

        // 2. Multi-unit sale — a chosen ProductUnit on the product.
        if (! empty($line['product_unit_id'])) {
            $pu = $product->productUnits->firstWhere('id', (int) $line['product_unit_id']);
            if ($pu) {
                $pu->loadMissing('unit');
                $qty = (float) ($line['quantity'] ?? 1);
                $unitKey = $unitConversion->normalizeKey($pu->unit?->symbol ?: $pu->unit?->name) ?: $productBaseUnit;
                $storedFactor = (float) $pu->conversion_factor;
                $factor = $storedFactor > 0 ? $storedFactor : 1.0;

                if ($unitKey !== $productBaseUnit
                    && $unitConversion->factor($unitKey)['dimension'] === $unitConversion->factor($productBaseUnit)['dimension']
                    && in_array($unitConversion->factor($unitKey)['dimension'], ['mass', 'volume'], true)) {
                    $factor = $unitConversion->factorRatio($unitKey, $productBaseUnit);
                } elseif ($storedFactor <= 0) {
                    try {
                        $factor = $unitConversion->factorRatio($unitKey, $productBaseUnit);
                    } catch (\Throwable) {
                        $factor = 1.0;
                    }
                }

                $unitPrice = $pu->price !== null && $pu->price !== ''
                    ? (float) $pu->price
                    : $basePrice * $factor;
                $perBase = $factor > 0 ? $unitPrice / $factor : $unitPrice;

                return [
                    'unit_price' => $perBase,
                    'quantity' => round($qty * $factor, 3),
                    'line_total' => round($unitPrice * $qty, 2),
                    'weight_kg' => null,
                    'weight_value' => null,
                    'weight_unit' => null,
                    'product_unit_id' => $pu->id,
                    'unit_quantity' => $qty,
                ];
            }
        }

        // 3. Plain / variant line — existing behaviour (variant override wins).
        $unitPrice = $basePrice;
        if (! empty($line['variant_id']) && $variants) {
            $variant = $variants->get($line['variant_id']);
            if ($variant && $variant->price !== null) {
                $unitPrice = (float) $variant->price;
            }
        }
        $qty = (float) ($line['quantity'] ?? 1);

        return [
            'unit_price' => $unitPrice,
            'quantity' => $qty,
            'line_total' => round($unitPrice * $qty, 2),
            'weight_kg' => null,
            'weight_value' => null,
            'weight_unit' => null,
            'product_unit_id' => null,
            'unit_quantity' => null,
        ];
    }

    /**
     * A record belongs to the active business when it is untagged (legacy) or
     * explicitly tagged with the active type. Mirrors GuardsBusinessType.
     */
    public function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === \App\Models\Setting::activeBusinessType();
    }
}
