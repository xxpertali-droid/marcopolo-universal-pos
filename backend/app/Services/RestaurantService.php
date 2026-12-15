<?php

namespace App\Services;

use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\KitchenStation;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosOrderItemModifier;
use App\Models\Product;
use App\Models\ProductVariant;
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
        $table->cleaning_started_at = null;
        $table->save();

        return $table->fresh();
    }

    /**
     * Release a table after its bill is settled.
     *
     * When the `table_cleaning_enabled` option is on the table enters the
     * `cleaning` step (tracked by `cleaning_started_at`) and is auto-freed once
     * the configured `table_cleaning_minutes` elapse; otherwise it is freed
     * immediately. A table with another UNPAID order still open is never touched.
     */
    public function settleAndReleaseTable(RestaurantTable $table): RestaurantTable
    {
        // Another party's open (unsettled) order is still on this table — never
        // release it, the guest has not finished.
        if ($table->activeOrders()->where('status', 'pending')->exists()) {
            return $table->fresh();
        }

        $cleaningEnabled = (bool) Setting::value('table_cleaning_enabled', true);
        if ($cleaningEnabled) {
            $table->status = 'cleaning';
            $table->cleaning_started_at = now();
        } else {
            $table->status = 'available';
            $table->cleaning_started_at = null;
        }
        $table->save();

        return $table->fresh();
    }

    /**
     * Auto-release tables stuck in `cleaning` once the configured duration has
     * elapsed. Called on the layout read so a finished clean is picked up by the
     * next poll without a cron. Returns the number of tables released.
     */
    public function releaseFinishedCleaning(): int
    {
        $minutes = max(0, (int) Setting::value('table_cleaning_minutes', 5));
        $cutoff = now()->subMinutes($minutes);

        return RestaurantTable::where('status', 'cleaning')
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('cleaning_started_at')
                  ->orWhere('cleaning_started_at', '<=', $cutoff);
            })
            ->update([
                'status' => 'available',
                'cleaning_started_at' => null,
            ]);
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
     * Generate (or regenerate) Kitchen Order Tickets for an order.
     *
     * A KOT carries every line that is not yet cancelled and not yet served.
     * Lines are ROUTED PER STATION: a line whose product declares a
     * `kitchen_station_id` is printed on that station's ticket; lines with no
     * station follow the order's requested station (or a single open-kitchen
     * ticket when no station is given). One ticket is created per station group.
     *
     * Only NEW items (kot_status null or served) are printed, so a later "send"
     * for the same order posts only the lines added since the last send — the
     * running-KOT behaviour. A retry that passes the same `kotKey` returns the
     * existing ticket instead of duplicating it (idempotent send).
     *
     * @return \Illuminate\Support\Collection<int, KitchenTicket>
     */
    public function generateKots(PosOrder $order, ?int $stationId = null, ?int $userId = null, ?string $notes = null, ?string $kotKey = null)
    {
        if ($stationId !== null && ! KitchenStation::whereKey($stationId)->exists()) {
            throw ValidationException::withMessages([
                'station' => 'The selected kitchen station no longer exists.',
            ]);
        }

        // Idempotency: a retried send with the same key never double-fires.
        if ($kotKey !== null) {
            $existing = KitchenTicket::where('pos_order_id', $order->id)
                ->where('kot_key', $kotKey)
                ->with('items', 'station', 'order')
                ->get();
            if ($existing->isNotEmpty()) {
                return $existing;
            }
        }

        $order->loadMissing('items.product', 'items.modifiers');

        // Only lines not yet sent to a ticket (or already served, for a re-fire)
        // are printed.
        $lines = $order->items
            ->filter(fn (PosOrderItem $i) => ! $i->is_cancelled && ($i->kot_status === null || $i->kot_status === 'served'))
            ->values();

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'There are no items to send to the kitchen.',
            ]);
        }

        // Route each line to its station: the product's own station wins, else the
        // order-requested station, else the default (single open-kitchen) ticket.
        $byStation = [];
        foreach ($lines as $line) {
            $resolved = $line->product?->kitchen_station_id ? (int) $line->product->kitchen_station_id : $stationId;
            $byStation[$resolved ?: 'default'][] = $line;
        }

        return DB::transaction(function () use ($order, $userId, $notes, $kotKey, $byStation) {
            $tickets = collect();
            foreach ($byStation as $stationKey => $stationLines) {
                $stationId = $stationKey === 'default' ? null : (int) $stationKey;

                $ticket = KitchenTicket::create([
                    'kot_number' => $this->nextKotNumber(),
                    'kot_key' => $kotKey,
                    'pos_order_id' => $order->id,
                    'kitchen_station_id' => $stationId,
                    'status' => 'pending',
                    'printed_at' => now(),
                    'printed_by' => $userId,
                    'reprinted_count' => 0,
                    'notes' => $notes,
                ]);

                foreach ($stationLines as $line) {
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

                $tickets->push($ticket);
            }

            $order->kot_printed_at = now();
            $order->kot_printed_by = $userId;
            $order->save();

            return $tickets;
        })->map(fn (KitchenTicket $t) => $t->load('items', 'station', 'order'));
    }

    /**
     * Generate a single KOT for an order (convenience wrapper used by callers
     * that only need one ticket — a product with no per-item station yields
     * exactly one). Keeps the historical single-station signature.
     */
    public function generateKot(PosOrder $order, ?int $stationId = null, ?int $userId = null, ?string $notes = null, ?string $kotKey = null): KitchenTicket
    {
        $tickets = $this->generateKots($order, $stationId, $userId, $notes, $kotKey);

        return $tickets->first();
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
     * The recipe ingredients deducted for the line at sale are returned to stock.
     */
    public function cancelItem(PosOrderItem $item, string $reason, int $userId, ?int $branchId = null): PosOrderItem
    {
        if ($item->is_cancelled) {
            throw ValidationException::withMessages([
                'item' => 'This item has already been cancelled.',
            ]);
        }

        DB::transaction(function () use ($item, $reason, $userId, $branchId) {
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

            // Return the recipe ingredients the sale consumed for this line.
            $this->reverseItemDeduction($item, $userId, $branchId);
        });

        return $item->fresh('modifiers');
    }

    /**
     * Return the recipe ingredients consumed by a single order line (item
     * cancellation or refund of one line). Best-effort: never blocks the cancel.
     */
    public function reverseItemDeduction(PosOrderItem $item, int $userId, ?int $branchId): void
    {
        $item->loadMissing('product.recipe.ingredients.ingredient', 'order');

        $product = $item->product;
        if (! $product || ! $product->recipe) {
            return;
        }

        $ref = $item->order?->order_number ?? 'item #'.$item->id;

        foreach ($product->recipe->ingredients as $ing) {
            $ingredient = $ing->ingredient;
            if (! $ingredient) {
                continue;
            }

            $qty = round((float) $ing->qty * (float) $item->quantity, 3);
            if ($qty <= 0) {
                continue;
            }

            try {
                $ingredient->adjustStock($qty, 'refund', 'Recipe reversal for '.$ref, $userId, $branchId);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Return the recipe ingredients consumed by an entire order (refund).
     * Lines already cancelled are skipped — their deduction was reversed when
     * the line was cancelled, so reversing again would double-restock.
     */
    public function reverseOrderDeduction(PosOrder $order, int $userId, ?int $branchId): void
    {
        $order->loadMissing('items.product.recipe.ingredients.ingredient');

        foreach ($order->items as $item) {
            if ($item->is_cancelled) {
                continue;
            }
            $this->reverseItemDeduction($item, $userId, $branchId);
        }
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
                ...(\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'business_type') ? ['business_type' => $source->business_type] : []),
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
     * Append one sale line (with its modifiers) to an open order, then recompute
     * the order totals and (when auto-send is on) fire a KOT for the new line.
     *
     * Stock is decremented here — the item is committed to this open order, so
     * the kitchen cannot oversell it before the bill is settled.
     */
    public function appendLineToOrder(PosOrder $order, array $line, array $modifiers, int $userId, ?int $branchId = null): PosOrderItem
    {
        $order->loadMissing('items');

        $saleLine = app(\App\Services\SaleLineService::class);
        $product = Product::find($line['product_id']);
        if (! $product || ! $product->is_active) {
            throw ValidationException::withMessages(['items' => 'A selected product is no longer available.']);
        }
        if (! $saleLine->belongsToActiveBusiness($product->business_type)) {
            throw ValidationException::withMessages(['items' => "Product \"{$product->name}\" belongs to another business type."]);
        }

        $pricing = $saleLine->linePricing($line, $product);
        $available = $product->availableAt($branchId);
        if ($available < $pricing['quantity']) {
            throw ValidationException::withMessages(['items' => "Insufficient stock for \"{$product->name}\" (only {$available} left)."]);
        }

        $item = DB::transaction(function () use ($order, $line, $modifiers, $product, $pricing, $userId, $branchId) {
            $item = PosOrderItem::create([
                'pos_order_id' => $order->id,
                'product_id' => $product->id,
                'variant_id' => ! empty($line['variant_id']) ? (int) $line['variant_id'] : null,
                'product_name' => $product->name,
                'unit_price' => $pricing['unit_price'],
                'quantity' => $pricing['quantity'],
                'line_total' => $pricing['line_total'],
                'weight_kg' => $pricing['weight_kg'],
                'product_unit_id' => $pricing['product_unit_id'],
                'unit_quantity' => $pricing['unit_quantity'],
            ]);

            foreach ($modifiers as $mod) {
                PosOrderItemModifier::create([
                    'pos_order_item_id' => $item->id,
                    'modifier_group_id' => $mod['group_id'],
                    'modifier_option_id' => $mod['option_id'],
                    'group_name' => $mod['group_name'],
                    'option_name' => $mod['option_name'],
                    'extra_price' => $mod['extra_price'],
                    'quantity' => $mod['quantity'],
                ]);
            }

            $product->tracksStock()
                ? $product->adjustStock(-$pricing['quantity'], 'sale', 'Order '.$order->order_number, $userId, $branchId)
                : null;

            return $item;
        });

        // Recompute totals + recipe food cost for the whole order, then (optionally)
        // send only the NEW line to the kitchen.
        $order->fresh()->loadMissing('items.product', 'items.modifiers');
        $this->applyRecipeCostsAndDeduct($order, $userId, $branchId);
        $this->recomputeTotals($order->fresh());

        if ((bool) Setting::value('auto_send_kot', true)) {
            $this->generateKots($order->fresh(), null, $userId);
        }

        return $item->fresh('modifiers');
    }

    /**
     * Settle an open dine-in order: mark it paid, post it to the ledger and
     * release the table (cleaning step when enabled). The order must currently be
     * `pending` — a settled order can never be re-settled.
     */
    public function settleOrder(PosOrder $order, array $payment, int $userId): PosOrder
    {
        if ($order->status !== 'pending') {
            throw ValidationException::withMessages([
                'order' => 'Only an open (pending) order can be settled.',
            ]);
        }

        $order->loadMissing('items');

        // Apply the payment to the order's running total.
        $method = $payment['method'] ?? 'cash';
        $paidAmount = (float) ($payment['paid_amount'] ?? $order->total);
        $paidAmount = min($paidAmount, (float) $order->total);
        $creditAmount = max(0, round((float) $order->total - $paidAmount, 2));

        $order->payment_method = $method;
        $order->paid_amount = $paidAmount;
        $order->credit_amount = $creditAmount;
        $order->status = 'paid';
        $order->save();

        // A settle posts the sale through the double-entry ledger.
        app(\App\Services\AccountService::class)->post('SALES', 'credit', (float) $order->total, now()->toDateString(), 'Sale '.$order->order_number, $order->order_number, $userId);
        if ($method === 'cash' || $paidAmount > 0) {
            app(\App\Services\AccountService::class)->post('CASH', 'debit', $paidAmount, now()->toDateString(), 'Sale '.$order->order_number, $order->order_number, $userId);
        }
        if ($creditAmount > 0) {
            app(\App\Services\AccountService::class)->post('AR', 'debit', $creditAmount, now()->toDateString(), 'Sale '.$order->order_number, $order->order_number, $userId);
        }

        // Release the table (cleaning step when enabled).
        if ($order->order_type === 'dine_in' && $order->restaurant_table_id) {
            $table = RestaurantTable::find($order->restaurant_table_id);
            if ($table) {
                $this->settleAndReleaseTable($table);
            }
        }

        return $order->fresh('items.modifiers', 'table', 'waiter');
    }

    /**
     * Auto-release reservations after a configurable grace period.
     *
     * A reservation due more than `reservation_grace_minutes` ago that was never
     * seated is marked no-show and its table is released (unless the table is
     * actually occupied by a seated party). Called on the layout read. Returns
     * the number of reservations released.
     */
    public function releaseExpiredReservations(): int
    {
        $minutes = max(0, (int) Setting::value('reservation_grace_minutes', 15));
        $cutoff = now()->subMinutes($minutes);

        $expired = \App\Models\RestaurantReservation::where('status', 'reserved')
            ->where('reserved_at', '<=', $cutoff)
            ->get();

        $count = 0;
        foreach ($expired as $reservation) {
            DB::transaction(function () use ($reservation, &$count) {
                $reservation->update(['status' => 'no_show']);
                $table = $reservation->table()->first();
                if ($table && $table->status === 'reserved') {
                    $table->update(['status' => 'available']);
                }
                $count++;
            });
        }

        return $count;
    }

    /**
     * Whether a table has an overlapping reservation (same table, same day,
     * within a 2-hour window) other than the reservation being edited. Used to
     * prevent double-booking a table at overlapping times.
     */
    public function hasOverlappingReservation(int $tableId, $at, ?int $exceptId = null): bool
    {
        $windowStart = \Carbon\Carbon::parse($at)->subMinutes(60);
        $windowEnd = \Carbon\Carbon::parse($at)->addMinutes(60);

        $query = \App\Models\RestaurantReservation::where('restaurant_table_id', $tableId)
            ->where('status', 'reserved')
            ->whereBetween('reserved_at', [$windowStart, $windowEnd]);
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->exists();
    }

    /**
     * Whether seating a table now would collide with a reservation due within
     * the next 30 minutes. Used to warn the cashier before seating a reserved
     * table (a seated party may need to be moved before the booking arrives).
     */
    public function seatingWithinThirtyMinutes(RestaurantTable $table): bool
    {
        return \App\Models\RestaurantReservation::where('restaurant_table_id', $table->id)
            ->where('status', 'reserved')
            ->whereBetween('reserved_at', [now(), now()->addMinutes(30)])
            ->exists();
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
