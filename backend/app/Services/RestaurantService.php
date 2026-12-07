<?php

namespace App\Services;

use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\KitchenStation;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restaurant vertical business logic.
 *
 * Owns the order/table lifecycle that is not safe to leave in a controller:
 *   - table status transitions (seat a party, free a table, mark bill printed)
 *   - Kitchen Order Ticket generation, reprint and per-item cancellation
 *   - recipe food-cost computation and ingredient stock deduction on sale
 *   - split bill, merge tables and move items between tables
 *
 * Kept independent of HTTP so it is unit-testable and reusable by the order
 * flow and the restaurant controllers.
 */
class RestaurantService
{
    /**
     * Seat a party at a table: attach the order and mark the table occupied.
     * A table already occupied by another open order is rejected.
     */
    public function seatOrderAtTable(PosOrder $order, RestaurantTable $table): PosOrder
    {
        if (! $table->is_active) {
            throw ValidationException::withMessages([
                'table' => 'The selected table is inactive.',
            ]);
        }

        if ($table->status === 'occupied' && $order->restaurant_table_id !== $table->id) {
            throw ValidationException::withMessages([
                'table' => 'Table "'.$table->name.'" is already occupied.',
            ]);
        }

        DB::transaction(function () use ($order, $table) {
            $order->restaurant_table_id = $table->id;
            $order->order_type = 'dine_in';
            $order->save();
            $table->status = 'occupied';
            $table->save();
        });

        return $order->fresh();
    }

    /**
     * Free a table once the bill is settled (or the party leaves).
     */
    public function freeTable(RestaurantTable $table): RestaurantTable
    {
        // No open (unsettled) order may remain at the table.
        if ($table->activeOrders()->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages([
                'table' => 'Cannot free the table while an unsettled order is open on it.',
            ]);
        }

        $table->status = 'available';
        $table->save();

        return $table->fresh();
    }

    /**
     * Mark a table as having its bill printed (between occupied and free).
     */
    public function markBillPrinted(RestaurantTable $table): RestaurantTable
    {
        $table->status = 'bill_printed';
        $table->save();

        return $table->fresh();
    }

    /**
     * Generate (or regenerate) a Kitchen Order Ticket for an order.
     *
     * A KOT carries every line that is not yet cancelled and not yet served on
     * the given station. A station id may be null for a single open-kitchen
     * layout (one ticket per order). Items are linked back to their order line
     * so a reprint or cancellation can be traced to the exact ticket line.
     */
    public function generateKot(PosOrder $order, ?int $stationId = null, ?int $userId = null, ?string $notes = null): KitchenTicket
    {
        if ($stationId !== null && ! KitchenStation::whereKey($stationId)->exists()) {
            throw ValidationException::withMessages([
                'station' => 'The selected kitchen station no longer exists.',
            ]);
        }

        $order->loadMissing('items.modifiers');

        // Only lines not yet sent to a ticket (or already served, for a re-fire)
        // are printed. A second generateKot for the same items is refused so a
        // double-fire cannot create duplicate tickets for the same dishes.
        $lines = $order->items
            ->filter(fn (PosOrderItem $i) => ! $i->is_cancelled && ($i->kot_status === null || $i->kot_status === 'served'))
            ->values();

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'There are no items to send to the kitchen.',
            ]);
        }

        $ticket = DB::transaction(function () use ($order, $stationId, $userId, $notes, $lines) {
            $ticket = KitchenTicket::create([
                'kot_number' => $this->nextKotNumber(),
                'pos_order_id' => $order->id,
                'kitchen_station_id' => $stationId,
                'status' => 'pending',
                'printed_at' => now(),
                'printed_by' => $userId,
                'reprinted_count' => 0,
                'notes' => $notes,
            ]);

            foreach ($lines as $line) {
                KitchenTicketItem::create([
                    'kitchen_ticket_id' => $ticket->id,
                    'pos_order_item_id' => $line->id,
                    'product_name' => $line->product_name,
                    'quantity' => (float) $line->quantity,
                    'notes' => $this->lineNotes($line),
                    'status' => 'pending',
                ]);

                $line->kitchen_ticket_id = $ticket->id;
                $line->kot_status = $line->kot_status ?: 'pending';
                $line->save();
            }

            $order->kot_printed_at = now();
            $order->kot_printed_by = $userId;
            $order->save();

            return $ticket;
        });

        return $ticket->load('items', 'station');
    }

    /**
     * Re-print an existing KOT: bump the counter and the timestamp.
     */
    public function reprintKot(KitchenTicket $ticket, int $userId): KitchenTicket
    {
        $ticket->reprinted_count = (int) $ticket->reprinted_count + 1;
        $ticket->last_reprinted_at = now();
        $ticket->printed_by = $userId;
        $ticket->save();

        return $ticket->fresh(['items', 'station', 'order']);
    }

    /**
     * Cancel an order line with a reason. The line is soft-cancelled (kept for
     * audit) and its KOT line is marked cancelled so the kitchen stops preparing.
     */
    public function cancelItem(PosOrderItem $item, string $reason, int $userId): PosOrderItem
    {
        if ($item->is_cancelled) {
            throw ValidationException::withMessages([
                'item' => 'This item has already been cancelled.',
            ]);
        }

        DB::transaction(function () use ($item, $reason, $userId) {
            $item->is_cancelled = true;
            $item->cancelled_at = now();
            $item->cancelled_by = $userId;
            $item->cancellation_reason = $reason;
            $item->save();

            if ($item->kitchen_ticket_id) {
                KitchenTicketItem::where('pos_order_item_id', $item->id)
                    ->where('status', '!=', 'cancelled')
                    ->update(['status' => 'cancelled']);
            }
        });

        return $item->fresh('modifiers');
    }

    /**
     * Compute and record the recipe (food) cost of every line of an order, and
     * deduct the ingredient stock for a sale.
     *
     * For each line whose product has a recipe, the line's food cost is set to
     * the recipe's unit cost × quantity. Ingredient deduction is best-effort:
     * an ingredient with insufficient stock is skipped (never blocks the sale)
     * and a stock-adjustment row records the deduction that did happen.
     */
    public function applyRecipeCostsAndDeduct(PosOrder $order, int $userId, ?int $branchId): void
    {
        $order->loadMissing('items.product.recipe.ingredients.ingredient');

        $totalFoodCost = 0.0;

        foreach ($order->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->recipe) {
                continue;
            }

            $recipe = $product->recipe;
            $unitCost = $recipe->unitCost();
            $foodCost = round($unitCost * (float) $item->quantity, 2);
            $item->food_cost = $foodCost;
            $item->save();

            $totalFoodCost += $foodCost;

            foreach ($recipe->ingredients as $ing) {
                $ingredient = $ing->ingredient;
                if (! $ingredient) {
                    continue;
                }

                $needed = round((float) $ing->qty * (float) $item->quantity, 3);
                $this->deductIngredient($ingredient, $needed, $order, $userId, $branchId);
            }
        }

        $order->food_cost = round($totalFoodCost, 2);
        $order->save();
    }

    /**
     * Best-effort ingredient deduction: deduct what is available, never go
     * below zero, and record a stock adjustment for the amount actually taken.
     */
    private function deductIngredient(Product $ingredient, float $needed, PosOrder $order, int $userId, ?int $branchId): void
    {
        if ($needed <= 0) {
            return;
        }

        $available = $ingredient->availableAt($branchId);
        $take = min($needed, $available);
        if ($take <= 0) {
            return;
        }

        try {
            $ingredient->adjustStock(
                -$take,
                'sale',
                'Ingredients for '.$order->order_number,
                $userId,
                $branchId
            );
        } catch (\Throwable $e) {
            // Never let an out-of-stock ingredient block a sale.
            report($e);
        }
    }

    /**
     * Split a bill: create a NEW order from a subset of an order's lines.
     *
     * The new order keeps the same customer/table/waiter and payment state is
     * left to the caller (the new order starts unsettled). The chosen lines are
     * MOVED to the new order so the original order keeps only the remainder.
     */
    public function splitOrder(PosOrder $source, array $itemIds, array $attributes = [], ?int $userId = null): PosOrder
    {
        if (empty($itemIds)) {
            throw ValidationException::withMessages([
                'items' => 'Select at least one item to split off.',
            ]);
        }

        $items = $source->items()->whereIn('id', $itemIds)->get();
        if ($items->count() !== count(array_unique($itemIds))) {
            throw ValidationException::withMessages([
                'items' => 'One or more selected items do not belong to this order.',
            ]);
        }

        $split = DB::transaction(function () use ($source, $items, $attributes, $userId) {
            $subtotal = round($items->sum('effectiveTotal'), 2);
            $foodCost = round($items->sum('food_cost'), 2);

            $new = PosOrder::create([
                'order_number' => $this->nextOrderNumber(),
                'user_id' => $userId ?? $source->user_id,
                'customer_id' => $source->customer_id,
                'branch_id' => $source->branch_id,
                'cash_register_id' => $source->cash_register_id,
                'currency' => $source->currency,
                'exchange_rate' => $source->exchange_rate,
                'order_type' => $source->order_type,
                'restaurant_table_id' => $source->restaurant_table_id,
                'waiter_id' => $source->waiter_id,
                'guests_count' => $source->guests_count,
                'service_charge_rate' => $source->service_charge_rate,
                'delivery_charge' => $source->delivery_charge,
                'delivery_address' => $source->delivery_address,
                'delivery_phone' => $source->delivery_phone,
                'delivery_customer_name' => $source->delivery_customer_name,
                'delivery_source' => $source->delivery_source,
                'delivery_note' => $source->delivery_note,
                'subtotal' => $subtotal,
                'tax' => 0,
                'discount_amount' => 0,
                'promotion_discount' => 0,
                'loyalty_discount' => 0,
                'food_cost' => $foodCost,
                'total' => 0,
                'paid_amount' => 0,
                'credit_amount' => 0,
                'payment_method' => $source->payment_method,
                'status' => 'pending',
            ]);

            foreach ($items as $item) {
                $item->pos_order_id = $new->id;
                $item->save();
            }

            // The source order keeps only the remaining lines; recompute its totals.
            $this->recomputeTotals($source);

            return $new;
        });

        return $split->load('items.modifiers', 'table', 'waiter');
    }

    /**
     * Merge two tables: move EVERY line of the source order onto the target
     * order, then settle the source as merged (status `merged`).
     */
    public function mergeOrders(PosOrder $source, PosOrder $target, ?int $userId = null): PosOrder
    {
        if ($source->id === $target->id) {
            throw ValidationException::withMessages([
                'order' => 'Cannot merge an order with itself.',
            ]);
        }
        if (in_array($source->status, ['paid', 'refunded', 'merged'], true)) {
            throw ValidationException::withMessages([
                'order' => 'Only an open order can be merged.',
            ]);
        }

        DB::transaction(function () use ($source, $target, $userId) {
            $source->items()->update(['pos_order_id' => $target->id]);
            $target->guests_count = (int) $target->guests_count + (int) $source->guests_count;
            $target->food_cost = round((float) $target->food_cost + (float) $source->food_cost, 2);
            $target->save();

            $source->status = 'merged';
            $source->save();

            $this->recomputeTotals($target);
        });

        return $target->fresh('items.modifiers');
    }

    /**
     * Move a set of lines from one order to another (between tables).
     */
    public function moveItems(PosOrder $from, PosOrder $to, array $itemIds): PosOrder
    {
        if (empty($itemIds)) {
            throw ValidationException::withMessages([
                'items' => 'Select at least one item to move.',
            ]);
        }

        $moved = $from->items()->whereIn('id', $itemIds)->get();
        if ($moved->count() !== count(array_unique($itemIds))) {
            throw ValidationException::withMessages([
                'items' => 'One or more selected items do not belong to this order.',
            ]);
        }

        DB::transaction(function () use ($from, $to, $moved) {
            foreach ($moved as $item) {
                $item->pos_order_id = $to->id;
                $item->save();
            }
            $this->recomputeTotals($from);
            $this->recomputeTotals($to);
        });

        return $to->fresh('items.modifiers');
    }

    /**
     * Recompute an order's subtotal/tax/total from its remaining lines.
     * Used after split/merge/move/cancel so the stored figures always agree
     * with the lines actually on the order.
     */
    public function recomputeTotals(PosOrder $order): void
    {
        $order->loadMissing('items.modifiers');

        $subtotal = round($order->items->sum('effectiveTotal'), 2);
        $foodCost = round($order->items->sum('food_cost'), 2);

        $taxRate = Setting::taxRate();
        $taxable = $subtotal;
        $tax = round($taxable * $taxRate, 2);
        $total = round($taxable + $tax + (float) $order->service_charge + (float) $order->delivery_charge + (float) $order->deal_charge, 2);

        $order->subtotal = $subtotal;
        $order->tax = $tax;
        $order->food_cost = $foodCost;
        $order->total = $total;
        $order->paid_amount = min($order->paid_amount ?: 0, $total);
        $order->credit_amount = max(0, round($total - $order->paid_amount, 2));
        $order->save();
    }

    /**
     * Human-readable modifier summary for a KOT line (e.g. "Extra cheese, Medium").
     */
    private function lineNotes(PosOrderItem $item): ?string
    {
        if ($item->relationLoaded('modifiers') && $item->modifiers->isNotEmpty()) {
            return $item->modifiers->pluck('option_name')->implode(', ');
        }

        return null;
    }

    /**
     * Next KOT number in the order's number space (KOT-<timestamp>-<rand>).
     */
    private function nextKotNumber(): string
    {
        return 'KOT-'.now()->format('ymdHis').'-'.random_int(100, 999);
    }

    /**
     * A unique order number for split orders.
     */
    private function nextOrderNumber(): string
    {
        $base = 'SPLIT-'.now()->format('ymdHis');
        $n = 0;
        while (PosOrder::where('order_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }
}
