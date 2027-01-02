<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\PosOrder;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RestaurantController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private RestaurantService $restaurant) {}

    /**
     * The floor plan: every active table with its current status and open
     * orders, grouped by floor then section so the frontend can render the
     * visual table layout. Also releases expired reservations and finished
     * cleaning steps so the next poll reflects them.
     */
    public function layout(Request $request)
    {
        $this->restaurant->releaseExpiredReservations();
        $this->restaurant->releaseFinishedCleaning();

        $tables = RestaurantTable::with('activeOrders.user:id,name', 'activeOrders.waiter:id,name')
            ->where('is_active', true)
            ->orderByRaw('floor IS NULL, floor ASC')
            ->orderByRaw('section IS NULL, section ASC')
            ->orderBy('name')
            ->get();

        // Upcoming (not yet passed) reservations, keyed by table id.
        $upcoming = \App\Models\RestaurantReservation::with('table:id,name,code')
            ->where(\App\Models\Setting::activeBusinessScope())
            ->where('status', 'reserved')
            ->where('reserved_at', '>=', now()->subMinutes(30))
            ->orderBy('reserved_at')
            ->get()
            ->groupBy('restaurant_table_id');

        $floors = [];
        foreach ($tables as $table) {
            $floorKey = $table->floor ?: 'Unassigned';
            $sectionKey = $table->section ?: 'General';
            $reservation = $upcoming->get($table->id)?->first();
            $floors[$floorKey][$sectionKey][] = [
                'id' => $table->id,
                'name' => $table->name,
                'code' => $table->code,
                'capacity' => $table->capacity,
                'status' => $table->status,
                'floor' => $table->floor,
                'section' => $table->section,
                'position_x' => $table->position_x,
                'position_y' => $table->position_y,
                'cleaning_started_at' => $table->cleaning_started_at,
                'reservation' => $reservation ? [
                    'id' => $reservation->id,
                    'guest_name' => $reservation->guest_name,
                    'guest_phone' => $reservation->guest_phone,
                    'guests_count' => $reservation->guests_count,
                    'reserved_at' => $reservation->reserved_at?->toIso8601String(),
                ] : null,
                'open_orders' => $table->activeOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'subtotal' => $o->subtotal,
                    'tax' => $o->tax,
                    'service_charge' => $o->service_charge,
                    'tip_amount' => $o->tip_amount,
                    'total' => $o->total,
                    'status' => $o->status,
                    'guests_count' => $o->guests_count,
                    'waiter_id' => $o->waiter_id,
                    'waiter' => $o->waiter?->name,
                    'elapsed_minutes' => $o->kot_printed_at
                        ? now()->diffInMinutes($o->kot_printed_at, true)
                        : ($o->created_at ? now()->diffInMinutes($o->created_at, true) : null),
                    'cashier' => $o->user?->name,
                ])->values(),
            ];
        }

        $summary = [
            'total' => $tables->count(),
            'available' => $tables->where('status', 'available')->count(),
            'occupied' => $tables->where('status', 'occupied')->count(),
            'reserved' => $tables->where('status', 'reserved')->count(),
            'cleaning' => $tables->where('status', 'cleaning')->count(),
            'bill_printed' => $tables->where('status', 'bill_printed')->count(),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Floor layout retrieved',
            'data' => ['floors' => $floors, 'summary' => $summary],
        ]);
    }

    /**
     * Transition a table's status (available/occupied/reserved/cleaning/bill_printed).
     */
    public function tableStatus(Request $request, RestaurantTable $table)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', RestaurantTable::STATUSES),
        ]);

        if ($data['status'] === 'available') {
            $this->restaurant->freeTable($table);
        } else {
            $table->update(['status' => $data['status']]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Table status updated',
            'data' => $this->presentTable($table->fresh()),
        ]);
    }

    /**
     * Seat an existing order at a table (marks the table occupied).
     */
    public function seat(Request $request, RestaurantTable $table)
    {
        $data = $request->validate([
            'order_id' => 'required|integer|exists:pos_orders,id',
        ]);

        $order = PosOrder::findOrFail($data['order_id']);
        $this->assertInActiveBusiness($order);
        $this->restaurant->seatOrderAtTable($order, $table);

        return response()->json([
            'success' => true,
            'message' => 'Order seated at table "'.$table->name.'"',
            'data' => $this->presentTable($table->fresh()),
        ]);
    }

    /**
     * Free a table (party left / bill settled).
     */
    public function free(RestaurantTable $table)
    {
        $this->restaurant->freeTable($table);

        return response()->json([
            'success' => true,
            'message' => 'Table freed',
            'data' => $this->presentTable($table->fresh()),
        ]);
    }

    /**
     * Mark a table's bill as printed (occupied -> bill_printed -> free).
     */
    public function markBillPrinted(RestaurantTable $table)
    {
        $this->restaurant->markBillPrinted($table);

        return response()->json([
            'success' => true,
            'message' => 'Bill marked as printed',
            'data' => $this->presentTable($table->fresh()),
        ]);
    }

    /**
     * Assign a waiter to an order.
     */
    public function assignWaiter(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'waiter_id' => 'required|integer|exists:users,id',
        ]);

        $waiter = User::findOrFail($data['waiter_id']);
        $order->update(['waiter_id' => $waiter->id]);

        return response()->json([
            'success' => true,
            'message' => 'Order assigned to waiter "'.$waiter->name.'"',
            'data' => $this->presentOrder($order->fresh(['items', 'table', 'waiter', 'kitchenTickets'])),
        ]);
    }

    /**
     * Active staff who can be assigned as a waiter on a dine-in order.
     * Cashier-readable (the POS waiter picker runs on the cashier terminal).
     */
    public function waiters()
    {
        $waiters = User::select('id', 'name', 'role')
            ->where('status', 'active')
            ->where(function ($q) {
                $q->where('business_type', \App\Models\Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->orderBy('name')
            ->get()
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Waiters retrieved',
            'data' => $waiters,
        ]);
    }

    /**
     * Set an order's priority (normal / high / urgent). Propagates to its open
     * kitchen tickets so the KDS can sort urgent tickets first.
     */
    public function orderPriority(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'priority' => 'required|in:normal,high,urgent',
        ]);

        $order->update(['priority' => $data['priority']]);
        $order->kitchenTickets()->whereIn('status', ['pending', 'preparing'])->update(['priority' => $data['priority']]);

        return response()->json([
            'success' => true,
            'message' => 'Order priority updated',
            'data' => $this->presentOrder($order->fresh(['items', 'table', 'waiter', 'kitchenTickets'])),
        ]);
    }

    /**
     * Split a bill: create a new order from a subset of the order's lines.
     */
    public function split(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer|exists:pos_order_items,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
        ]);

        $new = $this->restaurant->splitOrder($order, $data['item_ids'], [
            'customer_id' => $data['customer_id'] ?? null,
        ], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Order split — a new order was created.',
            'data' => [
                'original' => $this->presentOrder($order->fresh(['items.modifiers', 'table', 'waiter'])),
                'split' => $this->presentOrder($new),
            ],
        ], 201);
    }

    /**
     * Merge two tables: move all of the source order's lines onto the target.
     */
    public function merge(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'target_order_id' => 'required|integer|exists:pos_orders,id|different:'.(string) $order->id,
        ]);

        $target = PosOrder::findOrFail($data['target_order_id']);
        $this->assertInActiveBusiness($target);
        $this->restaurant->mergeOrders($order, $target, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Orders merged.',
            'data' => $this->presentOrder($target->fresh(['items.modifiers', 'table', 'waiter'])),
        ]);
    }

    /**
     * Move selected items from one order to another (between tables).
     */
    public function moveItems(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'target_order_id' => 'required|integer|exists:pos_orders,id|different:'.(string) $order->id,
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer|exists:pos_order_items,id',
        ]);

        $target = PosOrder::findOrFail($data['target_order_id']);
        $this->assertInActiveBusiness($target);
        $this->restaurant->moveItems($order, $target, $data['item_ids']);

        return response()->json([
            'success' => true,
            'message' => 'Items moved.',
            'data' => [
                'from' => $this->presentOrder($order->fresh(['items.modifiers', 'table', 'waiter'])),
                'to' => $this->presentOrder($target->fresh(['items.modifiers', 'table', 'waiter'])),
            ],
        ]);
    }

    /**
     * Full restaurant order detail (items, modifiers, table, waiter, KOTs).
     */
    public function orderDetail(PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        return response()->json([
            'success' => true,
            'message' => 'Order detail retrieved',
            'data' => $this->presentOrder($order->load(['items.modifiers', 'table', 'waiter', 'kitchenTickets.station', 'deals'])),
        ]);
    }

    /**
     * POS-ready notifications: KOT tickets (with their order + table) that are
     * READY and were updated after a `since` timestamp. The POS polls this to
     * show a "Table X: order ready" badge. Realtime-friendly — short polling now,
     * websocket-ready later.
     */
    public function readyNotifications(Request $request)
    {
        $since = $request->has('since')
            ? \Carbon\Carbon::parse($request->input('since'))
            : now()->subMinutes(5);

        $tickets = \App\Models\KitchenTicket::with('order.table:id,name,code', 'order:id,order_number,restaurant_table_id', 'station:id,name')
            ->where('status', 'ready')
            ->where('updated_at', '>=', $since)
            ->orderBy('updated_at')
            ->get()
            ->map(fn ($t) => [
                'ticket_id' => $t->id,
                'order_id' => $t->pos_order_id,
                'order_number' => $t->order?->order_number,
                'table_id' => $t->order?->restaurant_table_id,
                'table_name' => $t->order?->table?->name,
                'table_code' => $t->order?->table?->code,
                'station' => $t->station?->name,
                'status' => $t->status,
                'ready_at' => $t->updated_at,
            ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Ready notifications retrieved',
            'data' => ['since' => $since->toIso8601String(), 'items' => $tickets, 'count' => $tickets->count()],
        ]);
    }

    private function presentOrder(PosOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'order_type' => $o->order_type,
            'status' => $o->status,
            'subtotal' => $o->subtotal,
            'tax' => $o->tax,
            'discount_amount' => $o->discount_amount,
            'service_charge' => $o->service_charge,
            'service_charge_rate' => $o->service_charge_rate,
            'delivery_charge' => $o->delivery_charge,
            'deal_charge' => $o->deal_charge,
            'food_cost' => $o->food_cost,
            'total' => $o->total,
            'priority' => $o->priority,
            'scheduled_for' => $o->scheduled_for?->toIso8601String(),
            'tip_amount' => $o->tip_amount,
            'tip_waiter_id' => $o->tip_waiter_id,
            'channel' => $o->channel,
            'ready_at' => $o->ready_at?->toIso8601String(),
            'guests_count' => $o->guests_count,
            'table' => $o->table ? ['id' => $o->table->id, 'name' => $o->table->name] : null,
            'waiter' => $o->waiter ? ['id' => $o->waiter->id, 'name' => $o->waiter->name] : null,
            'customer_id' => $o->customer_id,
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'line_total' => $i->line_total,
                'modifiers_total' => $i->modifiers_total,
                'effective_total' => $i->effective_total,
                'is_cancelled' => (bool) $i->is_cancelled,
                'cancellation_reason' => $i->cancellation_reason,
                'kot_status' => $i->kot_status,
                'course' => $i->course,
                'seat_number' => $i->seat_number,
                'food_cost' => $i->food_cost,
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
                'priority' => $t->priority ?: 'normal',
                'station' => $t->station?->name,
                'printed_at' => $t->printed_at,
                'started_at' => $t->started_at?->toIso8601String(),
                'ready_at' => $t->ready_at?->toIso8601String(),
                'reprinted_count' => $t->reprinted_count,
            ])->values(),
            'deals' => $o->deals->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'price' => $d->price, 'quantity' => $d->quantity])->values(),
            'created_at' => $o->created_at,
        ];
    }

    private function presentTable(RestaurantTable $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'capacity' => $t->capacity,
            'status' => $t->status,
            'floor' => $t->floor,
            'section' => $t->section,
            'position_x' => $t->position_x,
            'position_y' => $t->position_y,
            'is_active' => (bool) $t->is_active,
        ];
    }
}
