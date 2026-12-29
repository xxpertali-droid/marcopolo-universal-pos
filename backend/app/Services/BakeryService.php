<?php

namespace App\Services;

use App\Models\BakeryDiscountRule;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionPlan;
use App\Models\Recipe;
use App\Models\Setting;
use App\Models\Wastage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bakery vertical business logic.
 *
 *   - production: run a recipe's batch (deduct raw ingredients, add finished
 *     stock, record the batch) and execute a daily production plan as a unit.
 *   - wastage: record an end-of-day write-off (value = qty × purchase price),
 *     deduct the stock and audit it through the stock-adjustment machinery.
 *   - discount: resolve the in-force same-day discount rule for a product at a
 *     time of day and compute the effective (discounted) selling price.
 *
 * Kept HTTP-free so it is unit-testable and reusable by the controllers.
 */
class BakeryService
{
    /**
     * Produce a batch: consume the recipe's ingredients, add the finished stock
     * and record the batch. Returns the batch (ingredients are deducted before
     * the product is added so an insufficient-ingredient error aborts all of it).
     */
    public function produce(Recipe $recipe, float $qty, int $userId, ?int $branchId, ?string $producedAt = null): ProductionBatch
    {
        $qty = (float) $qty;
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Quantity must be greater than zero.']);
        }

        $recipe->loadMissing('ingredients.ingredient', 'product');

        return DB::transaction(function () use ($recipe, $qty, $userId, $branchId, $producedAt) {
            foreach ($recipe->ingredients as $ing) {
                $needed = round((float) $ing->qty * $qty, 3);
                $ing->ingredient->adjustStock(
                    -$needed,
                    'production',
                    "Production of {$recipe->name}",
                    $userId,
                    $branchId
                );
            }

            $recipe->product->adjustStock(
                $qty,
                'production',
                "Production of {$recipe->name}",
                $userId,
                $branchId
            );

            return ProductionBatch::create([
                'recipe_id' => $recipe->id,
                'qty_produced' => (int) round($qty),
                'cost' => $recipe->costFor($qty),
                'produced_by' => $userId,
                'produced_at' => $producedAt ?: now(),
            ]);
        });
    }

    /**
     * Execute a daily production plan: produce every item's planned quantity as
     * one batch each, then mark the plan completed. Aborts (rolls back) if any
     * recipe lacks ingredients — nothing is half-produced.
     *
     * @return array{batches: array, produced_items: int}
     */
    public function runPlan(ProductionPlan $plan, int $userId, ?int $branchId): array
    {
        if (in_array($plan->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'plan' => 'A '.$plan->status.' plan cannot be run again.',
            ]);
        }

        $plan->loadMissing('items.recipe.product', 'items.recipe.ingredients.ingredient');
        if ($plan->items->isEmpty()) {
            throw ValidationException::withMessages([
                'plan' => 'The plan has no items to produce.',
            ]);
        }

        $batches = [];
        $producedItems = 0;

        DB::transaction(function () use ($plan, $userId, $branchId, &$batches, &$producedItems) {
            foreach ($plan->items as $item) {
                $qty = (float) $item->planned_qty;
                $batch = $this->produce($item->recipe, $qty, $userId, $branchId, $plan->plan_date->startOfDay());
                $item->produced_qty = $qty;
                $item->save();
                $batches[] = $batch->id;
                $producedItems++;
            }

            $plan->status = 'completed';
            $plan->save();
        });

        return ['batches' => $batches, 'produced_items' => $producedItems];
    }

    /**
     * Record a wastage write-off: deduct the product's stock and store the entry
     * with its value (qty × purchase price). The stock deduction is audited as a
     * `wastage` stock adjustment.
     */
    public function recordWastage(Product $product, float $quantity, string $reason, string $entryDate, int $userId, ?int $branchId, ?string $notes = null, ?string $spoilageType = null, ?int $batchId = null): Wastage
    {
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }

        $value = round((float) $product->purchase_price * $quantity, 2);

        return DB::transaction(function () use ($product, $quantity, $reason, $entryDate, $userId, $branchId, $notes, $value, $spoilageType, $batchId) {
            $product->adjustStock(
                -$quantity,
                'wastage',
                'Wastage: '.$reason,
                $userId,
                $branchId
            );

            // Batch-tracked grocery products: pull the written-off units from
            // the lots as well so batch and aggregate stock stay consistent.
            $batchTracked = \App\Models\ProductBatch::where('product_id', $product->id)
                ->where('quantity', '>', 0)
                ->exists();
            if ($batchTracked) {
                app(\App\Services\Grocery\FefoBatchService::class)
                    ->deductFromBatches($product, $quantity, $batchId);
            }

            return Wastage::create([
                'product_id' => $product->id,
                'batch_id' => $batchId,
                'quantity' => $quantity,
                'reason' => $reason,
                'spoilage_type' => $spoilageType,
                'value' => $value,
                'entry_date' => $entryDate,
                'notes' => $notes,
                'business_type' => Setting::activeBusinessType(),
                'entered_by' => $userId,
            ]);
        });
    }

    /**
     * The in-force same-day discount rule for a product at a time of day.
     *
     * A product-specific rule wins over the catch-all (product_id null) rule;
     * only the highest active matching rule is returned. When `$autoOnly` is
     * true only auto-applied rules are considered.
     */
    public function ruleFor(Product $product, ?string $time = null, bool $autoOnly = false): ?BakeryDiscountRule
    {
        $rules = BakeryDiscountRule::where('is_active', true)
            ->where(function ($q) use ($product) {
                $q->where('product_id', $product->id)
                  ->orWhereNull('product_id');
            })
            ->when($autoOnly, fn ($q) => $q->where('is_auto', true))
            ->orderByRaw('product_id IS NULL, discount_percent DESC')
            ->get();

        foreach ($rules as $rule) {
            if ($rule->appliesAt($time)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The effective selling price of a product at a time of day, applying the
     * in-force discount rule (if any).
     *
     * @return array{price: float, original_price: float, discount_percent: float, rule_id: ?int, discounted: bool}
     */
    public function effectivePrice(Product $product, ?string $time = null): array
    {
        $base = (float) $product->selling_price;
        $rule = $this->ruleFor($product, $time);

        if (! $rule) {
            return [
                'price' => $base,
                'original_price' => $base,
                'discount_percent' => 0,
                'rule_id' => null,
                'discounted' => false,
            ];
        }

        $percent = (float) $rule->discount_percent;
        $discounted = round($base * (1 - $percent / 100), 2);

        return [
            'price' => $discounted,
            'original_price' => $base,
            'discount_percent' => $percent,
            'rule_id' => $rule->id,
            'discounted' => true,
        ];
    }

    /**
     * The recipe (food) cost of a sold order line, for the production-vs-sales
     * report. Falls back to 0 when the product has no recipe.
     */
    public function lineFoodCost(PosOrderItem $item): float
    {
        $recipe = $item->product?->recipe;

        return $recipe ? $recipe->costFor((float) $item->quantity) : 0.0;
    }
}
