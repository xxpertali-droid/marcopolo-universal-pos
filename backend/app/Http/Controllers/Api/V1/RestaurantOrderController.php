<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\PosOrder;
use App\Models\PosOrderDeal;
use App\Models\PosOrderItem;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InvoiceNumberService;
use App\Services\RestaurantService;
use App\Services\SaleLineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restaurant open-order (running tab) flow.
 *
 * A dine-in table accumulates items on ONE open (pending) order which is billed
 * once at the end:
 *   - openOrderAtTable  — seat a party, start a pending order on the table
 *   - addItems          — add more items to the open order (running KOT: only
 *                         the NEW lines are sent to the kitchen)
 *   - settle            — close the bill: mark paid, post the ledger, release
 *                         the table (cleaning step when enabled)
 *
 * This complements the counter checkout (OrderController) which posts a single
 * paid sale in one shot. Non-restaurant flows and the quick bill-on-create path
 * are unchanged.
 */
class RestaurantOrderController extends Controller
{
    use GuardsBusinessType;

    public function __construct(
        private RestaurantService $restaurant,
        private SaleLineService $lines,
    ) {}

    /**
     * Seat a party at a table and open a pending order. Returns the open order
     * (an existing open order on the table is returned untouched — a table has
     * exactly one open tab).
     */
    public function open(Request $request, RestaurantTable $restaurantTable)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|min:1',
            'items.*.course' => 'nullable|in:starter,main,dessert,drink',
            'items.*.seat_number' => 'nullable|integer|min:1',
            'guests_count' => 'nullable|integer|min:1',
            'waiter_id' => 'nullable|integer|exists:users,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'service_charge_rate' => 'nullable|numeric|min:0|max:100',
            'order_type' => 'nullable|in:dine_in,takeaway,delivery',
            'priority' => 'nullable|in:normal,high,urgent',
            'scheduled_for' => 'nullable|date',
            'channel' => 'nullable|in:pos,qr,online',
        ]);

        // M2 (security-reviewer, 2026-12-15): a waiter (user) tagged with another
        // business type can never be assigned to this vertical's open order.
        if (! empty($data['waiter_id'])) {
            $waiterType = User::whereKey($data['waiter_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($waiterType)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This waiter belongs to another business type.',
                ], 422);
            }
        }

        // A table can only host ONE open (pending) tab. Re-selecting an occupied
        // table resumes its existing tab; the submitted lines are appended to it
        // as a running round (the POS uses one call to "open or add").
        $existing = $restaurantTable->activeOrders()->where('status', 'pending')->first();
        if ($existing) {
            if (isset($data['guests_count'])) {
                $existing->guests_count = $data['guests_count'];
            }
            if (! empty($data['waiter_id'])) {
                $existing->waiter_id = $data['waiter_id'];
            }
            if (! empty($data['customer_id']) && ! $existing->customer_id) {
                $existing->customer_id = $data['customer_id'];
            }
            $existing->save();

            foreach ($data['items'] as $line) {
                $this->restaurant->appendLineToOrder($existing, $line, $this->resolveModifiers($line, $line['product_id']), $request->user()->id, $request->user()->branch_id);
            }

            return response()->json([
                'success' => true,
                'message' => 'Items added to the open tab on table "'.$restaurantTable->name.'"',
                'data' => $this->present($existing->fresh(['items.modifiers', 'table', 'waiter', 'kitchenTickets', 'payments'])),
            ]);
        }

        $order = DB::transaction(function () use ($request, $restaurantTable, $data) {
            $orderNumber = app(InvoiceNumberService::class)->next();

            $order = PosOrder::create([
                'order_number' => $orderNumber,
                'user_id' => $request->user()->id,
                'branch_id' => $request->user()->branch_id,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
                'cash_register_id' => optional(\App\Models\CashRegister::where('user_id', $request->user()->id)->where('status', 'open')->latest('id')->first())->id,
                'currency' => \App\Services\CurrencyService::code(),
                'exchange_rate' => \App\Services\CurrencyService::rate(\App\Services\CurrencyService::code()),
                'order_type' => $data['order_type'] ?? 'dine_in',
                'channel' => $data['channel'] ?? 'pos',
                'priority' => $data['priority'] ?? 'normal',
                'scheduled_for' => $data['scheduled_for'] ?? null,
                'restaurant_table_id' => $restaurantTable->id,
                'guests_count' => $data['guests_count'] ?? 1,
                'waiter_id' => $data['waiter_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                // Service-charge rate the running bill uses (0 when the
                // vertical's flag is off). The caller may override it.
                'service_charge_rate' => \App\Support\BusinessType::activeFlagEnabled('service_charge_enabled')
                    ? min(max((float) ($data['service_charge_rate'] ?? \App\Models\Setting::value('service_charge_rate', 0)), 0), 100)
                    : 0,
                'service_charge' => 0,
                'subtotal' => 0,
                'tax' => 0,
                'discount_amount' => 0,
                'promotion_discount' => 0,
                'loyalty_discount' => 0,
                'total' => 0,
                'paid_amount' => 0,
                'credit_amount' => 0,
                'payment_method' => 'cash',
                'status' => 'pending',
            ]);

            // Seat the party at the table (occupied).
            $restaurantTable->status = 'occupied';
            $restaurantTable->save();

            return $order;
        });

        foreach ($data['items'] as $line) {
            $this->restaurant->appendLineToOrder($order, $line, $this->resolveModifiers($line, $line['product_id']), $request->user()->id, $request->user()->branch_id);
        }

        app(AuditService::class)->log('restaurant.order_opened', $request->user()->id, [
            'order' => $order->order_number,
            'table' => $restaurantTable->name,
        ], 'Open order started on table '.$restaurantTable->name, PosOrder::class, $order->id);

        return response()->json([
            'success' => true,
            'message' => 'Order opened on table "'.$restaurantTable->name.'"',
            'data' => $this->present($order->fresh(['items.modifiers', 'table', 'waiter', 'kitchenTickets'])),
        ], 201);
    }

    /**
     * Add more items to an open order (running tab). Only the newly added lines
     * are sent to the kitchen when auto-send is on; earlier lines keep their KOT.
     */
    public function addItems(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|min:1',
            'items.*.course' => 'nullable|in:starter,main,dessert,drink',
            'items.*.seat_number' => 'nullable|integer|min:1',
            'guests_count' => 'nullable|integer|min:1',
        ]);

        if ($order->status !== 'pending') {
            throw ValidationException::withMessages([
                'order' => 'Only an open (pending) order can receive more items.',
            ]);
        }

        if (isset($data['guests_count'])) {
            $order->guests_count = $data['guests_count'];
            $order->save();
        }

        foreach ($data['items'] as $line) {
            $this->restaurant->appendLineToOrder($order, $line, $this->resolveModifiers($line, $line['product_id']), $request->user()->id, $request->user()->branch_id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Items added to the open order',
            'data' => $this->present($order->fresh(['items.modifiers', 'table', 'waiter', 'kitchenTickets'])),
        ], 201);
    }

    /**
     * Close the bill for an open order: mark it paid, post the ledger and release
     * the table (cleaning step when enabled).
     */
    public function settle(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'method' => 'nullable|string|max:30',
            'paid_amount' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            // Customer (for credit / loyalty when the tab was opened without one).
            'customer_id' => 'nullable|integer|exists:customers,id',
            // Tip + service charge
            'tip_amount' => 'nullable|numeric|min:0',
            'tip_waiter_id' => 'nullable|integer|exists:users,id',
            'waiter_id' => 'nullable|integer|exists:users,id',
            'service_charge_rate' => 'nullable|numeric|min:0|max:100',
            // Loyalty
            'redeem_points' => 'nullable|integer|min:0',
            // Split payments (POS sends one or more tender lines)
            'payments' => 'nullable|array|min:1',
            'payments.*.method_code' => 'nullable|string|max:30',
            'payments.*.method_id' => 'nullable|integer|exists:payment_methods,id',
            'payments.*.amount' => 'required|numeric|min:0.01',
            'payments.*.change' => 'nullable|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:255',
        ]);

        if ($order->status !== 'pending') {
            throw ValidationException::withMessages([
                'order' => 'Only an open (pending) order can be settled.',
            ]);
        }

        if (! empty($data['discount'])) {
            $order->discount_amount = (float) $data['discount'];
            $order->save();
        }

        // The tab may have been opened without a customer (walk-in) and the
        // cashier picks one at settlement (required for credit / loyalty).
        if (! empty($data['customer_id']) && ! $order->customer_id) {
            $order->customer_id = (int) $data['customer_id'];
            $order->save();
        }

        // The POS assigns the waiter at settlement (when it wasn't set on open).
        if (! empty($data['waiter_id'])) {
            $waiterType = User::whereKey($data['waiter_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($waiterType)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This waiter belongs to another business type.',
                ], 422);
            }
            $order->waiter_id = (int) $data['waiter_id'];
            $order->save();
        }

        $order = $this->restaurant->settleOrder($order, $data, $request->user()->id);

        app(AuditService::class)->log('restaurant.order_settled', $request->user()->id, [
            'order' => $order->order_number,
            'total' => $order->total,
            'method' => $order->payment_method,
            'tip' => $order->tip_amount,
        ], 'Open order settled', PosOrder::class, $order->id);

        return response()->json([
            'success' => true,
            'message' => 'Order '.$order->order_number.' settled',
            'data' => $this->present($order->fresh(['items.modifiers', 'table', 'waiter', 'payments'])),
        ]);
    }

    private function resolveModifiers(array $line, int $productId): array
    {
        $product = \App\Models\Product::find($productId);

        return $this->lines->resolveLineModifiers($line, $product);
    }

    private function present(PosOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'order_type' => $o->order_type,
            'status' => $o->status,
            'subtotal' => $o->subtotal,
            'tax' => $o->tax,
            'discount_amount' => $o->discount_amount,
            'loyalty_discount' => $o->loyalty_discount,
            'loyalty_points_used' => $o->loyalty_points_used,
            'service_charge' => $o->service_charge,
            'service_charge_rate' => $o->service_charge_rate,
            'delivery_charge' => $o->delivery_charge,
            'deal_charge' => $o->deal_charge,
            'food_cost' => $o->food_cost,
            'total' => $o->total,
            'paid_amount' => $o->paid_amount,
            'credit_amount' => $o->credit_amount,
            'payment_method' => $o->payment_method,
            'currency' => $o->currency,
            'exchange_rate' => $o->exchange_rate,
            'customer' => $o->customer ? ['id' => $o->customer->id, 'name' => $o->customer->name] : null,
            'payments' => $o->payments->map(fn ($p) => [
                'id' => $p->id,
                'method' => $p->paymentMethod?->code,
                'amount' => $p->amount,
                'change' => $p->change_amount,
            ])->values(),
            'priority' => $o->priority,
            'scheduled_for' => $o->scheduled_for?->toIso8601String(),
            'tip_amount' => $o->tip_amount,
            'tip_waiter_id' => $o->tip_waiter_id,
            'channel' => $o->channel,
            'ready_at' => $o->ready_at?->toIso8601String(),
            'guests_count' => $o->guests_count,
            'table' => $o->table ? ['id' => $o->table->id, 'name' => $o->table->name, 'code' => $o->table->code] : null,
            'waiter' => $o->waiter ? ['id' => $o->waiter->id, 'name' => $o->waiter->name] : null,
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'modifiers_total' => $i->modifiers_total,
                'effective_total' => $i->effective_total,
                'is_cancelled' => (bool) $i->is_cancelled,
                'kot_status' => $i->kot_status,
                'course' => $i->course,
                'seat_number' => $i->seat_number,
                'modifiers' => $i->modifiers->map(fn ($m) => [
                    'group_name' => $m->group_name,
                    'option_name' => $m->option_name,
                    'extra_price' => $m->extra_price,
                ])->values(),
            ])->values(),
            'kot_tickets' => $o->kitchenTickets->map(fn ($t) => [
                'id' => $t->id,
                'kot_number' => $t->kot_number,
                'status' => $t->status,
                'station' => $t->station?->name,
            ])->values(),
            'created_at' => $o->created_at,
        ];
    }
}
