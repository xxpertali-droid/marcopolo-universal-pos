<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PosOrder;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RestaurantController extends Controller
{
    public function __construct(private RestaurantService $restaurant) {}

    /**
     * The floor plan: every active table with its current status and open
     * orders, grouped by floor then section so the frontend can render the
     * visual table layout.
     */
    public function layout(Request $request)
    {
        $tables = RestaurantTable::with('activeOrders.user:id,name')
            ->where('is_active', true)
            ->orderByRaw('floor IS NULL, floor ASC')
            ->orderByRaw('section IS NULL, section ASC')
            ->orderBy('name')
            ->get();

        $floors = [];
        foreach ($tables as $table) {
            $floorKey = $table->floor ?: 'Unassigned';
            $sectionKey = $table->section ?: 'General';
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
                'open_orders' => $table->activeOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'total' => $o->total,
                    'status' => $o->status,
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
     * Split a bill: create a new order from a subset of the order's lines.
     */
    public function split(Request $request, PosOrder $order)
    {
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
        $data = $request->validate([
            'target_order_id' => 'required|integer|exists:pos_orders,id|different:'.(string) $order->id,
        ]);

        $target = PosOrder::findOrFail($data['target_order_id']);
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
        $data = $request->validate([
            'target_order_id' => 'required|integer|exists:pos_orders,id|different:'.(string) $order->id,
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer|exists:pos_order_items,id',
        ]);

        $target = PosOrder::findOrFail($data['target_order_id']);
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
        return response()->json([
            'success' => true,
            'message' => 'Order detail retrieved',
            'data' => $this->presentOrder($order->load(['items.modifiers', 'table', 'waiter', 'kitchenTickets.station', 'deals'])),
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
                'station' => $t->station?->name,
                'printed_at' => $t->printed_at,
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
