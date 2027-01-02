<?php

namespace App\Services;

use App\Models\CateringEvent;
use App\Models\CateringEventQuote;
use App\Models\CateringEventRecipe;
use App\Models\Product;
use App\Models\Recipe;

/**
 * Event costing + quotation snapshots.
 *
 * Cost is assembled from live sources (recipes, staff, equipment rental,
 * delivery, production) plus explicit cost lines. Revenue is the event total
 * less approved/paid refunds. Quotation snapshots are immutable versions of
 * the commercial terms, so guest-count / menu edits never erase history.
 */
class CateringCostingService
{
    /**
     * Full cost breakdown + profitability for an event.
     *
     * @return array<string, mixed>
     */
    public function breakdown(CateringEvent $event): array
    {
        $manual = $event->costLines()->get()->groupBy('category');

        $manualTotal = fn (string $cat): float => round((float) ($manual[$cat] ?? collect())->sum('amount'), 2);

        // --- Ingredients + packaging from menu lines and event recipes ---
        $ingredientCost = 0.0;
        $packagingCost = 0.0;
        $menuLines = [];

        foreach ((array) ($event->menu ?? []) as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $qty = (float) ($line['quantity'] ?? 0);
            $product = $productId ? Product::find($productId) : null;
            $recipe = $productId ? Recipe::where('product_id', $productId)->where('is_active', true)->with('ingredients.ingredient')->first() : null;

            if ($recipe) {
                $lineCost = $recipe->costFor($qty);
                $linePackaging = round((float) $recipe->packaging_cost * $qty, 2);
            } else {
                $lineCost = round((float) ($product?->purchase_price ?? 0) * $qty, 2);
                $linePackaging = 0.0;
            }

            $ingredientCost += $lineCost;
            $packagingCost += $linePackaging;
            $menuLines[] = [
                'product_id' => $productId,
                'name' => $line['name'] ?? ($product?->name ?? "Product #{$productId}"),
                'quantity' => $qty,
                'ingredient_cost' => round($lineCost, 2),
                'packaging_cost' => round($linePackaging, 2),
            ];
        }

        $recipeLines = $event->recipeLines()->with('recipe.ingredients.ingredient')->get();
        foreach ($recipeLines as $line) {
            $recipe = $line->recipe;
            $guests = (int) $line->guests;
            $batches = (float) $line->batches;

            if ($recipe) {
                $ingredientCost += $recipe->costFor($guests);
                $packagingCost += round((float) $recipe->packaging_cost * $batches, 2);
            }
        }

        $ingredientCost = round($ingredientCost + $manualTotal('ingredient'), 2);
        $packagingCost = round($packagingCost + $manualTotal('packaging'), 2);

        // --- Production (planned items) ---
        $productionCost = 0.0;
        foreach ($event->productionPlans()->with('items')->get() as $plan) {
            foreach ($plan->items as $item) {
                $productionCost += (float) $item->unit_cost * (float) $item->planned_qty;
            }
        }
        $productionCost = round($productionCost + $manualTotal('production'), 2);

        // --- Labour / transport / equipment from live operational rows ---
        $labourCost = round((float) $event->staffAssignments()->sum('charge') + $manualTotal('labour'), 2);
        $transportCost = round((float) $event->deliveries()->sum('cost') + $manualTotal('transportation'), 2);
        $equipmentCost = round((float) $event->equipmentIssues()->sum('rental_charge') + $manualTotal('equipment'), 2);

        // Venue rental cost is an additional expense when the event is linked to
        // a managed venue (a free-text venue name carries no cost).
        $venueCost = 0.0;
        if ($event->venue_id) {
            $venueCost = round((float) (\App\Models\CateringVenue::whereKey($event->venue_id)->value('rental_cost') ?? 0), 2);
        }
        $additionalCost = round($manualTotal('additional') + $venueCost, 2);

        $totalCost = round($ingredientCost + $productionCost + $labourCost + $transportCost
            + $equipmentCost + $packagingCost + $additionalCost, 2);

        $refunds = $event->refundTotal();
        $revenue = round(max(0, (float) $event->total - $refunds), 2);
        $profit = round($revenue - $totalCost, 2);
        $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.0;

        return [
            'categories' => [
                'ingredient' => $ingredientCost,
                'production' => $productionCost,
                'labour' => $labourCost,
                'transportation' => $transportCost,
                'equipment' => $equipmentCost,
                'packaging' => $packagingCost,
                'additional' => $additionalCost,
            ],
            'menu_lines' => $menuLines,
            'recipe_lines' => $recipeLines->map(fn (CateringEventRecipe $r) => [
                'id' => $r->id,
                'recipe_id' => $r->recipe_id,
                'name' => $r->name,
                'guests' => $r->guests,
                'yield_qty' => (float) $r->yield_qty,
                'batches' => (float) $r->batches,
                'unit_price' => (float) $r->unit_price,
            ])->values(),
            'total_cost' => $totalCost,
            'venue_cost' => $venueCost,
            'revenue' => $revenue,
            'refunds' => $refunds,
            'profit' => $profit,
            'margin_percent' => $margin,
            'cost_per_guest' => (int) $event->guests > 0 ? round($totalCost / (int) $event->guests, 2) : 0.0,
            'revenue_per_guest' => (int) $event->guests > 0 ? round($revenue / (int) $event->guests, 2) : 0.0,
        ];
    }

    /**
     * Create an immutable quotation snapshot of the event's current terms.
     */
    public function snapshot(CateringEvent $event, ?int $userId = null, ?string $notes = null): CateringEventQuote
    {
        $version = (int) CateringEventQuote::where('catering_event_id', $event->id)->max('version') + 1;

        $breakdown = $this->breakdown($event);

        return CateringEventQuote::create([
            'catering_event_id' => $event->id,
            'version' => $version,
            'guest_count' => (int) $event->guests,
            'pricing_mode' => $event->pricing_mode,
            'per_head_rate' => (float) $event->per_head_rate,
            'package_price' => (float) $event->package_price,
            'discount' => (float) $event->discount,
            'extra_items' => $event->extra_items ?? [],
            'menu' => $event->menu ?? [],
            'recipe_items' => $event->recipeLines()->get()->map(fn ($r) => [
                'name' => $r->name, 'guests' => $r->guests, 'batches' => (float) $r->batches,
            ])->values()->all(),
            'total' => (float) $event->total,
            'cost' => $breakdown['total_cost'],
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    /**
     * Ingredient needs for an event (product_id => quantity), used for
     * reservations and production planning.
     *
     * Menu lines with a recipe explode into their ingredients; a dish without a
     * recipe reserves the dish product itself. Event recipe lines explode scaled
     * by guest count.
     *
     * @return array<int, array{product_id: int, quantity: float, name: string}>
     */
    public function ingredientNeeds(CateringEvent $event): array
    {
        $needs = [];

        $add = function (int $productId, float $qty) use (&$needs): void {
            if ($productId <= 0 || $qty <= 0) {
                return;
            }
            $needs[$productId] = ($needs[$productId] ?? 0) + $qty;
        };

        foreach ((array) ($event->menu ?? []) as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $qty = (float) ($line['quantity'] ?? 0);
            if ($productId <= 0 || $qty <= 0) {
                continue;
            }

            $recipe = Recipe::where('product_id', $productId)->where('is_active', true)
                ->with('ingredients')->first();

            if (! $recipe || $recipe->ingredients->isEmpty()) {
                $add($productId, $qty);
                continue;
            }

            $yield = (float) $recipe->yield_qty;
            $batches = $yield > 0 ? $qty / $yield : 0.0;
            foreach ($recipe->ingredients as $ing) {
                $wastage = 1 + ((float) $ing->wastage_percent / 100);
                $add((int) $ing->ingredient_product_id, (float) $ing->qty * $batches * $wastage);
            }
        }

        foreach ($event->recipeLines()->with('recipe.ingredients')->get() as $line) {
            $recipe = $line->recipe;
            if (! $recipe) {
                continue;
            }
            $yield = (float) $recipe->yield_qty;
            $batches = $yield > 0 ? (int) $line->guests / $yield : 0.0;
            foreach ($recipe->ingredients as $ing) {
                $wastage = 1 + ((float) $ing->wastage_percent / 100);
                $add((int) $ing->ingredient_product_id, (float) $ing->qty * $batches * $wastage);
            }
        }

        $products = Product::whereIn('id', array_keys($needs))->get()->keyBy('id');

        return collect($needs)->map(fn ($qty, $id) => [
            'product_id' => (int) $id,
            'quantity' => round($qty, 3),
            'name' => $products[$id]->name ?? "Product #{$id}",
        ])->values()->all();
    }
}
