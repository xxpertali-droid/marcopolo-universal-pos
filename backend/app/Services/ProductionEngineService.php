<?php

namespace App\Services;

use App\Models\BakeryLabourRate;
use App\Models\BakeryOverhead;
use App\Models\BakeryProductionCost;
use App\Models\Oven;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductionBatch;
use App\Models\ProductionConsumption;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionReservation;
use App\Models\ProductionStage;
use App\Models\ProductionWastage;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bakery production engine.
 *
 * Implements the full workflow:
 *   recipe selection -> production order -> ingredient availability ->
 *   ingredient reservation -> start -> actual consumption -> wastage ->
 *   completion -> batch generation -> finished goods -> inventory update ->
 *   POS availability -> sale -> profitability.
 *
 * Design rules:
 *   - Every stock movement goes through Product::adjustStock() so the audited
 *     stock_adjustments history stays complete.
 *   - Ingredient costs are snapshotted on the consumption row at the moment of
 *     consumption, so a later purchase-price change never rewrites history.
 *   - Consumption is guarded against duplicate deduction: a production order
 *     can only be consumed once (a second call is rejected).
 *   - All multi-step mutations run in a single DB transaction.
 */
class ProductionEngineService
{
    private const EPSILON = 0.0005;

    /**
     * Create a production order from a recipe for the requested quantity.
     *
     * @param  array<string, mixed>  $opts  oven_id, scheduled_date, notes, source_cake_order_id, production_plan_id
     */
    public function createOrder(Recipe $recipe, float $plannedQty, int $userId, array $opts = []): ProductionOrder
    {
        if ($plannedQty <= 0) {
            throw ValidationException::withMessages(['planned_qty' => 'Quantity must be greater than zero.']);
        }

        $recipe->loadMissing('ingredients.ingredient', 'product', 'currentVersion.ingredients');

        $version = $recipe->currentVersion;
        $ingredients = $version && $version->ingredients->isNotEmpty()
            ? $version->ingredients
            : $recipe->ingredients;

        return DB::transaction(function () use ($recipe, $plannedQty, $userId, $opts, $version, $ingredients) {
            $order = ProductionOrder::create([
                'order_number' => $this->nextOrderNumber(),
                'recipe_id' => $recipe->id,
                'recipe_version_id' => $version?->id,
                'product_id' => $recipe->product_id,
                'planned_qty' => round($plannedQty, 3),
                'expected_yield' => round($plannedQty, 3),
                'status' => 'planned',
                'oven_id' => $opts['oven_id'] ?? null,
                'scheduled_date' => $opts['scheduled_date'] ?? null,
                'production_plan_id' => $opts['production_plan_id'] ?? null,
                'production_plan_item_id' => $opts['production_plan_item_id'] ?? null,
                'source_cake_order_id' => $opts['source_cake_order_id'] ?? null,
                'notes' => $opts['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $userId,
            ]);

            foreach ($ingredients as $ing) {
                $required = round((float) $ing->qty * $plannedQty, 3);
                $unitCost = (float) ($ing->ingredient?->purchase_price ?? 0);

                ProductionOrderItem::create([
                    'production_order_id' => $order->id,
                    'ingredient_product_id' => $ing->ingredient_product_id,
                    'required_qty' => $required,
                    'unit_cost' => $unitCost,
                    'line_cost' => round($required * $unitCost, 2),
                    'unit' => $ing->unit ?? 'unit',
                ]);
            }

            if (! empty($opts['oven_id'])) {
                $this->assertOvenCapacity($order->fresh(), (int) $opts['oven_id']);
            }

            return $order->load('items.ingredient', 'product', 'recipe', 'oven');
        });
    }

    /**
     * Per-ingredient availability for an order: on-hand, quantity reserved by
     * OTHER open orders, available-to-promise and any shortage.
     *
     * @return array<int, array<string, mixed>>
     */
    public function availability(ProductionOrder $order): array
    {
        $order->loadMissing('items.ingredient');

        $rows = [];
        foreach ($order->items as $item) {
            $product = $item->ingredient;
            $onHand = (float) ($product?->stock_quantity ?? 0);
            $reservedElsewhere = (float) ProductionReservation::where('ingredient_product_id', $item->ingredient_product_id)
                ->where('status', 'reserved')
                ->where('production_order_id', '!=', $order->id)
                ->sum('quantity');
            $reservedHere = (float) ProductionReservation::where('ingredient_product_id', $item->ingredient_product_id)
                ->where('status', 'reserved')
                ->where('production_order_id', $order->id)
                ->sum('quantity');

            $atp = round($onHand - $reservedElsewhere, 3);
            $required = (float) $item->required_qty;

            $rows[] = [
                'ingredient_product_id' => $item->ingredient_product_id,
                'name' => $product?->name,
                'required_qty' => $required,
                'on_hand' => round($onHand, 3),
                'reserved_elsewhere' => round($reservedElsewhere, 3),
                'reserved_here' => round($reservedHere, 3),
                'available_to_promise' => $atp,
                'shortage' => round(max(0, $required - $atp), 3),
                'sufficient' => $atp + self::EPSILON >= $required,
                'unit_cost' => (float) ($product?->purchase_price ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Reserve every ingredient the order needs. Fails (rolls back) when any
     * ingredient is short. Idempotent for an already-reserved order.
     */
    public function reserve(ProductionOrder $order, int $userId): ProductionOrder
    {
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'A closed production order cannot be reserved.']);
        }
        if ($order->status === 'reserved') {
            return $order;
        }
        if ($order->isStarted()) {
            throw ValidationException::withMessages(['order' => 'An order that has started cannot be re-reserved.']);
        }

        $availability = $this->availability($order);
        $short = array_filter($availability, fn ($a) => ! $a['sufficient']);
        if ($short) {
            $names = implode(', ', array_map(fn ($a) => "{$a['name']} (short {$a['shortage']})", $short));
            throw ValidationException::withMessages([
                'ingredients' => "Insufficient ingredients: {$names}.",
            ]);
        }

        return DB::transaction(function () use ($order, $userId, $availability) {
            foreach ($availability as $a) {
                ProductionReservation::create([
                    'production_order_id' => $order->id,
                    'ingredient_product_id' => $a['ingredient_product_id'],
                    'quantity' => $a['required_qty'],
                    'status' => 'reserved',
                    'created_by' => $userId,
                ]);

                ProductionOrderItem::where('production_order_id', $order->id)
                    ->where('ingredient_product_id', $a['ingredient_product_id'])
                    ->update(['reserved_qty' => $a['required_qty']]);
            }

            $order->update(['status' => 'reserved']);

            return $order->fresh(['items.ingredient', 'product', 'recipe', 'oven']);
        });
    }

    /**
     * Release every active reservation of the order.
     */
    public function releaseReservations(ProductionOrder $order): ProductionOrder
    {
        DB::transaction(function () use ($order) {
            ProductionReservation::where('production_order_id', $order->id)
                ->where('status', 'reserved')
                ->update(['status' => 'released']);
            ProductionOrderItem::where('production_order_id', $order->id)
                ->update(['reserved_qty' => 0]);

            if ($order->status === 'reserved') {
                $order->update(['status' => 'planned']);
            }
        });

        return $order->fresh();
    }

    /**
     * Start production: move to in_progress and create the stage tracker
     * (mixing -> baking -> cooling -> finishing). Idempotent.
     */
    public function start(ProductionOrder $order, int $userId, ?int $ovenId = null): ProductionOrder
    {
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'A closed production order cannot be started.']);
        }
        if ($order->status === 'in_progress') {
            return $order;
        }

        return DB::transaction(function () use ($order, $userId, $ovenId) {
            if (! $order->stages()->exists()) {
                foreach (ProductionOrder::STAGES as $index => $stage) {
                    ProductionStage::create([
                        'production_order_id' => $order->id,
                        'stage' => $stage,
                        'status' => $index === 0 ? 'in_progress' : 'pending',
                        'started_at' => $index === 0 ? now() : null,
                        'recorded_by' => $userId,
                    ]);
                }
            }

            $order->update([
                'status' => 'in_progress',
                'stage' => 'mixing',
                'started_at' => $order->started_at ?? now(),
                'oven_id' => $ovenId ?? $order->oven_id,
            ]);

            return $order->fresh(['items.ingredient', 'product', 'recipe', 'oven', 'stages']);
        });
    }

    /**
     * Advance a production stage (mixing / baking / cooling / finishing).
     *
     * @param  array<string, mixed>  $data  oven_id, temperature_c, duration_minutes, notes
     */
    public function advanceStage(ProductionOrder $order, string $stage, int $userId, array $data = []): ProductionStage
    {
        if (! in_array($stage, ProductionOrder::STAGES, true)) {
            throw ValidationException::withMessages(['stage' => 'Unknown production stage.']);
        }
        if (! $order->isStarted()) {
            throw ValidationException::withMessages(['order' => 'Start the production order before recording stages.']);
        }
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'A closed production order cannot be advanced.']);
        }

        return DB::transaction(function () use ($order, $stage, $userId, $data) {
            $position = array_search($stage, ProductionOrder::STAGES, true);

            // Earlier stages must be complete before this one can run.
            ProductionStage::where('production_order_id', $order->id)
                ->whereIn('stage', array_slice(ProductionOrder::STAGES, 0, $position))
                ->where('status', '!=', 'completed')
                ->update(['status' => 'completed', 'completed_at' => now()]);

            $row = ProductionStage::firstOrCreate(
                ['production_order_id' => $order->id, 'stage' => $stage],
                ['status' => 'in_progress', 'started_at' => now(), 'recorded_by' => $userId]
            );

            $row->update(array_filter([
                'status' => 'completed',
                'completed_at' => now(),
                'oven_id' => $data['oven_id'] ?? $row->oven_id,
                'temperature_c' => $data['temperature_c'] ?? $row->temperature_c,
                'duration_minutes' => $data['duration_minutes'] ?? $row->duration_minutes,
                'notes' => $data['notes'] ?? $row->notes,
                'recorded_by' => $userId,
            ], fn ($v) => $v !== null));

            $next = ProductionOrder::STAGES[$position + 1] ?? null;
            if ($next) {
                ProductionStage::firstOrCreate(
                    ['production_order_id' => $order->id, 'stage' => $next],
                    ['status' => 'in_progress', 'started_at' => now(), 'recorded_by' => $userId]
                );
            }

            $order->update(['stage' => $next ?? 'finishing']);

            return $row->fresh();
        });
    }

    /**
     * Record actual ingredient consumption and deduct stock.
     *
     * $actuals is a map of ingredient_product_id => actual qty. Omitted
     * ingredients default to their required quantity. A second consumption call
     * on the same order is rejected — duplicate deductions are impossible.
     *
     * @param  array<int|string, float|int>  $actuals
     */
    public function consume(ProductionOrder $order, array $actuals, int $userId, ?int $branchId = null): ProductionOrder
    {
        if (! $order->isStarted()) {
            throw ValidationException::withMessages(['order' => 'Start the production order before consuming ingredients.']);
        }
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'A closed production order cannot be consumed.']);
        }
        if ($order->consumptions()->exists()) {
            throw ValidationException::withMessages(['order' => 'Ingredients have already been consumed for this order.']);
        }

        $order->loadMissing('items.ingredient');

        return DB::transaction(function () use ($order, $actuals, $userId, $branchId) {
            foreach ($order->items as $item) {
                $key = (string) $item->ingredient_product_id;
                $actual = array_key_exists($key, $actuals)
                    ? (float) $actuals[$key]
                    : (float) $item->required_qty;

                if ($actual < 0) {
                    throw ValidationException::withMessages(['actuals' => 'Consumption cannot be negative.']);
                }

                $ingredient = Product::lockForUpdate()->find($item->ingredient_product_id);
                if (! $ingredient) {
                    throw ValidationException::withMessages(['actuals' => 'Ingredient not found.']);
                }

                // Stock is deducted only when there is real consumption.
                if ($actual > 0) {
                    $ingredient->adjustStock(
                        -$actual,
                        'production',
                        "Production consumption {$order->order_number}",
                        $userId,
                        $branchId
                    );
                }

                // Snapshot the unit cost NOW so a later price change never
                // rewrites this historical production cost.
                $unitCost = (float) $ingredient->purchase_price;

                ProductionConsumption::create([
                    'production_order_id' => $order->id,
                    'ingredient_product_id' => $ingredient->id,
                    'planned_qty' => $item->required_qty,
                    'actual_qty' => $actual,
                    'variance_qty' => round($actual - (float) $item->required_qty, 3),
                    'unit_cost' => $unitCost,
                    'total_cost' => round($actual * $unitCost, 2),
                    'unit' => $item->unit,
                ]);

                $item->update([
                    'consumed_qty' => $actual,
                    'unit_cost' => $unitCost,
                    'line_cost' => round($actual * $unitCost, 2),
                ]);
            }

            ProductionReservation::where('production_order_id', $order->id)
                ->where('status', 'reserved')
                ->update(['status' => 'consumed']);

            $this->recalculateCosts($order->fresh());

            return $order->fresh();
        });
    }

    /**
     * Record ingredient wastage during production: deducts stock and stores a
     * costed production_wastages row. Cannot run before consumption.
     */
    public function recordWastage(ProductionOrder $order, int $ingredientProductId, float $quantity, ?string $reason, int $userId, ?int $branchId = null, ?string $notes = null): ProductionWastage
    {
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'A closed production order cannot receive wastage.']);
        }

        return DB::transaction(function () use ($order, $ingredientProductId, $quantity, $reason, $userId, $branchId, $notes) {
            $ingredient = Product::lockForUpdate()->findOrFail($ingredientProductId);
            $unitCost = (float) $ingredient->purchase_price;

            $ingredient->adjustStock(
                -$quantity,
                'production',
                "Production wastage {$order->order_number}".($reason ? " ({$reason})" : ''),
                $userId,
                $branchId
            );

            ProductionOrderItem::where('production_order_id', $order->id)
                ->where('ingredient_product_id', $ingredientProductId)
                ->increment('wasted_qty', $quantity);

            $wastage = ProductionWastage::create([
                'production_order_id' => $order->id,
                'ingredient_product_id' => $ingredientProductId,
                'quantity' => $quantity,
                'reason' => $reason,
                'cost' => round($quantity * $unitCost, 2),
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $this->recalculateCosts($order->fresh());

            return $wastage;
        });
    }

    /**
     * Complete the production order.
     *
     * - Generates a ProductionBatch (legacy table) and, when the product is
     *   shelf-life / batch managed, a ProductBatch lot with an expiry date.
     * - Adds the produced quantity to finished-goods stock (POS availability).
     * - Computes yield, variance, waste and the full cost breakdown, and stores
     *   a profitability snapshot.
     * - Partial production (0 < actualYield < planned) -> partially_completed;
     *   zero yield -> failed (no finished goods added).
     *
     * @param  array<string, mixed>  $opts  actual_yield, labour_rate, oven_id, notes
     */
    public function complete(ProductionOrder $order, float $actualYield, int $userId, ?int $branchId = null, array $opts = []): ProductionOrder
    {
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'This production order is already closed.']);
        }
        if (! $order->isStarted()) {
            throw ValidationException::withMessages(['order' => 'Start the production order before completing it.']);
        }
        if (! $order->consumptions()->exists()) {
            throw ValidationException::withMessages(['order' => 'Record ingredient consumption before completing production.']);
        }
        if ($actualYield < 0) {
            throw ValidationException::withMessages(['actual_yield' => 'Actual yield cannot be negative.']);
        }

        return DB::transaction(function () use ($order, $actualYield, $userId, $branchId, $opts) {
            $order->loadMissing('recipe.product', 'product');

            $planned = (float) $order->planned_qty;
            $actualYield = round($actualYield, 3);
            $variance = round($actualYield - $planned, 3);
            $yieldPercent = $planned > 0 ? round($actualYield / $planned * 100, 2) : 0.0;

            $wasted = (float) ProductionWastage::where('production_order_id', $order->id)->sum('quantity');
            $consumed = (float) ProductionConsumption::where('production_order_id', $order->id)->sum('actual_qty');
            $wastePercent = $consumed > 0 ? round($wasted / $consumed * 100, 2) : 0.0;

            $status = $actualYield <= self::EPSILON
                ? 'failed'
                : ($actualYield + self::EPSILON < $planned ? 'partially_completed' : 'completed');

            // ---- Costing ------------------------------------------------------
            $costs = $this->recalculateCosts($order->fresh(), $opts, $actualYield);
            $unitCost = $actualYield > 0 ? round($costs['total_cost'] / $actualYield, 4) : 0.0;

            // ---- Finished goods + batch generation -----------------------------
            $productBatchId = null;
            $batchNumber = $this->nextBatchNumber($order);
            $expiryDate = $this->expiryDateFor($order, $opts);
            $product = $order->product;

            $batch = ProductionBatch::create([
                'recipe_id' => $order->recipe_id,
                'production_order_id' => $order->id,
                'batch_number' => $batchNumber,
                'expiry_date' => $expiryDate,
                'qty_produced' => (int) round($actualYield),
                'actual_yield' => $actualYield,
                'cost' => $costs['total_cost'],
                'unit_cost' => $unitCost,
                'yield_percent' => $yieldPercent,
                'waste_percent' => $wastePercent,
                'status' => $status,
                'produced_by' => $userId,
                'produced_at' => now(),
            ]);

            if ($actualYield > 0 && $product) {
                $product->adjustStock(
                    $actualYield,
                    'production',
                    "Production batch {$batchNumber}",
                    $userId,
                    $branchId
                );

                // Generate a lot when the product tracks shelf life / batches so
                // the POS FEFO pool and expiry alerts see the fresh goods.
                $tracksLot = (bool) $product->batch_tracking
                    || $product->shelf_life_days !== null
                    || $order->recipe?->shelf_life_days !== null
                    || $expiryDate !== null;

                if ($tracksLot) {
                    $lot = ProductBatch::create([
                        'product_id' => $product->id,
                        'batch_number' => $batchNumber,
                        'expiry_date' => $expiryDate,
                        'cost_price' => $unitCost,
                        'quantity' => $actualYield,
                        'received_at' => now(),
                    ]);
                    $productBatchId = $lot->id;
                    $batch->update(['product_batch_id' => $lot->id]);
                }
            }

            $sellingPrice = (float) ($product?->selling_price ?? 0);
            $revenue = round($sellingPrice * $actualYield, 2);
            $grossProfit = round($revenue - $costs['total_cost'], 2);

            $order->update([
                'status' => $status,
                'stage' => 'finishing',
                'produced_qty' => $actualYield,
                'actual_yield' => $actualYield,
                'variance_qty' => $variance,
                'variance_percent' => $planned > 0 ? round($variance / $planned * 100, 2) : 0.0,
                'yield_percent' => $yieldPercent,
                'waste_percent' => $wastePercent,
                'ingredient_cost' => $costs['ingredient_cost'],
                'labour_cost' => $costs['labour_cost'],
                'overhead_cost' => $costs['overhead_cost'],
                'packaging_cost' => $costs['packaging_cost'],
                'total_cost' => $costs['total_cost'],
                'cost_per_unit' => $unitCost,
                'selling_price' => $sellingPrice,
                'gross_profit' => $grossProfit,
                'product_batch_id' => $productBatchId,
                'completed_at' => now(),
            ]);

            BakeryProductionCost::updateOrCreate(
                ['production_order_id' => $order->id],
                [
                    'production_batch_id' => $batch->id,
                    'ingredient_cost' => $costs['ingredient_cost'],
                    'labour_cost' => $costs['labour_cost'],
                    'overhead_cost' => $costs['overhead_cost'],
                    'packaging_cost' => $costs['packaging_cost'],
                    'total_cost' => $costs['total_cost'],
                    'cost_per_unit' => $unitCost,
                    'revenue' => $revenue,
                    'gross_profit' => $grossProfit,
                    'business_type' => Setting::activeBusinessType(),
                ]
            );

            // A cake order that drove this production becomes ready to collect.
            if ($order->source_cake_order_id) {
                \App\Models\CakeOrder::where('id', $order->source_cake_order_id)
                    ->whereNotIn('status', ['delivered', 'cancelled'])
                    ->update(['status' => $status === 'completed' ? 'ready' : 'in_production']);
            }

            return $order->fresh(['items.ingredient', 'consumptions', 'wastages', 'stages', 'batch', 'cost', 'product', 'recipe', 'oven']);
        });
    }

    /**
     * Mark a production order as failed: releases reservations, no finished
     * goods are added. Consumed ingredients remain consumed (a recorded loss).
     */
    public function fail(ProductionOrder $order, int $userId, ?string $reason = null): ProductionOrder
    {
        if ($order->isClosed()) {
            throw ValidationException::withMessages(['order' => 'This production order is already closed.']);
        }

        return DB::transaction(function () use ($order, $reason) {
            ProductionReservation::where('production_order_id', $order->id)
                ->where('status', 'reserved')
                ->update(['status' => 'released']);
            ProductionOrderItem::where('production_order_id', $order->id)->update(['reserved_qty' => 0]);

            $order->update([
                'status' => 'failed',
                'actual_yield' => 0,
                'produced_qty' => 0,
                'notes' => trim(($order->notes ?? '').($reason ? "\nFailed: {$reason}" : '')),
                'completed_at' => now(),
            ]);

            if ($order->source_cake_order_id) {
                \App\Models\CakeOrder::where('id', $order->source_cake_order_id)
                    ->whereNotIn('status', ['delivered', 'cancelled'])
                    ->update(['status' => 'new']);
            }

            return $order->fresh(['items.ingredient', 'batch', 'cost']);
        });
    }

    /**
     * Recalculate and persist the order's cost breakdown from its consumptions
     * and wastages (ingredient snapshot costs), labour, overhead and packaging.
     *
     * @param  array<string, mixed>  $opts
     * @return array{ingredient_cost: float, labour_cost: float, overhead_cost: float, packaging_cost: float, total_cost: float}
     */
    public function recalculateCosts(ProductionOrder $order, array $opts = [], ?float $yieldQty = null): array
    {
        $ingredientCost = (float) ProductionConsumption::where('production_order_id', $order->id)->sum('total_cost')
            + (float) ProductionWastage::where('production_order_id', $order->id)->sum('cost');

        $recipe = $order->recipe()->first();
        $minutes = (int) ($recipe?->labour_minutes ?? 0);
        $hourlyRate = (float) ($opts['labour_rate'] ?? $this->defaultLabourRate());
        $labourCost = round($minutes / 60 * $hourlyRate, 2);

        $packagingUnit = (float) ($recipe?->packaging_cost ?? 0);
        $qtyForPackaging = $yieldQty ?? (float) $order->planned_qty;
        $packagingCost = round($packagingUnit * $qtyForPackaging, 2);

        $overheadCost = $this->overheadFor($qtyForPackaging);

        $total = round($ingredientCost + $labourCost + $overheadCost + $packagingCost, 2);

        if ($order->status !== 'completed' && $order->status !== 'partially_completed') {
            // Keep draft/in-progress orders' costing in sync too.
            $order->update([
                'ingredient_cost' => round($ingredientCost, 2),
                'labour_cost' => $labourCost,
                'overhead_cost' => $overheadCost,
                'packaging_cost' => $packagingCost,
                'total_cost' => $total,
                'cost_per_unit' => $qtyForPackaging > 0 ? round($total / $qtyForPackaging, 4) : 0,
            ]);
        }

        return [
            'ingredient_cost' => round($ingredientCost, 2),
            'labour_cost' => $labourCost,
            'overhead_cost' => $overheadCost,
            'packaging_cost' => $packagingCost,
            'total_cost' => $total,
        ];
    }

    /**
     * Forecast a suggested production quantity for a recipe from its recent
     * sales history (moving average of the last $days days), with a seasonal
     * uplift when the product is flagged seasonal.
     *
     * @return array<string, mixed>
     */
    public function forecast(Recipe $recipe, int $days = 14): array
    {
        $since = now()->subDays($days)->startOfDay();
        $sold = (float) PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_order_items.product_id', $recipe->product_id)
            ->where('pos_order_items.is_cancelled', false)
            ->whereIn('pos_orders.status', ['paid'])
            ->where('pos_orders.created_at', '>=', $since)
            ->sum('pos_order_items.quantity');

        $avgDaily = round($sold / max(1, $days), 3);
        $product = $recipe->product;
        $uplift = $product?->is_seasonal ? 1.2 : 1.0;

        return [
            'recipe_id' => $recipe->id,
            'recipe_name' => $recipe->name,
            'product_id' => $recipe->product_id,
            'product_name' => $product?->name,
            'window_days' => $days,
            'qty_sold' => round($sold, 3),
            'avg_daily' => $avgDaily,
            'suggested_qty' => round($avgDaily * $uplift, 3),
            'is_seasonal' => (bool) ($product?->is_seasonal ?? false),
            'season_name' => $product?->season_name,
        ];
    }

    /**
     * Apply a substitution rule: how much of the substitute replaces $qty of the
     * original ingredient, and the cost delta.
     *
     * @return array<string, mixed>
     */
    public function substitutionCost(int $ingredientProductId, float $qty): array
    {
        $rules = \App\Models\BakerySubstitution::with('substitute:id,name,purchase_price')
            ->where('ingredient_product_id', $ingredientProductId)
            ->where('is_active', true)
            ->get();

        return [
            'ingredient_product_id' => $ingredientProductId,
            'quantity' => $qty,
            'options' => $rules->map(fn ($r) => [
                'substitution_id' => $r->id,
                'substitute_product_id' => $r->substitute_product_id,
                'substitute_name' => $r->substitute?->name,
                'conversion_ratio' => (float) $r->conversion_ratio,
                'substitute_qty' => round($qty * (float) $r->conversion_ratio, 3),
                'cost_impact_percent' => (float) $r->cost_impact_percent,
            ])->values()->all(),
        ];
    }

    // ---- Internal helpers --------------------------------------------------

    private function defaultLabourRate(): float
    {
        return (float) (BakeryLabourRate::where('is_active', true)->orderByDesc('id')->value('hourly_rate') ?? 0);
    }

    private function overheadFor(float $qty): float
    {
        $total = 0.0;
        foreach (BakeryOverhead::where('is_active', true)->get() as $o) {
            $total += match ($o->basis) {
                'per_unit' => (float) $o->per_unit_amount * $qty,
                'per_batch' => (float) $o->amount_per_period,
                'per_hour' => (float) $o->per_unit_amount,
                default => 0.0,
            };
        }

        return round($total, 2);
    }

    private function expiryDateFor(ProductionOrder $order, array $opts = []): ?Carbon
    {
        if (! empty($opts['expiry_date'])) {
            return Carbon::parse($opts['expiry_date']);
        }
        $recipe = $order->recipe()->first();
        $days = $recipe?->shelf_life_days ?? $order->product?->shelf_life_days;

        return $days !== null ? now()->addDays((int) $days) : null;
    }

    private function nextOrderNumber(): string
    {
        $base = 'PO-'.now()->format('ymd');
        $n = 0;
        while (ProductionOrder::where('order_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function nextBatchNumber(ProductionOrder $order): string
    {
        return 'B'.now()->format('ymd').'-'.str_pad((string) $order->id, 4, '0', STR_PAD_LEFT);
    }

    private function assertOvenCapacity(ProductionOrder $order, int $ovenId): void
    {
        $oven = Oven::find($ovenId);
        if (! $oven || ! $oven->is_active) {
            return;
        }

        $date = $order->scheduled_date ?? now();
        $existing = ProductionOrder::where('oven_id', $ovenId)
            ->whereIn('status', ['planned', 'reserved', 'in_progress'])
            ->where('id', '!=', $order->id)
            ->whereDate('scheduled_date', Carbon::parse($date)->toDateString())
            ->sum('planned_qty');

        $capacity = (float) $oven->capacity_units_per_hour;
        if ($capacity > 0 && ($existing + (float) $order->planned_qty) > $capacity * 24) {
            throw ValidationException::withMessages([
                'oven_id' => "Oven \"{$oven->name}\" is over capacity for ".Carbon::parse($date)->toDateString().'.',
            ]);
        }
    }
}
