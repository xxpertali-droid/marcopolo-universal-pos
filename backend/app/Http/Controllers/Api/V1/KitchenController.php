<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KitchenStation;
use App\Models\KitchenTicket;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class KitchenController extends Controller
{
    public function __construct(private RestaurantService $restaurant) {}

    /**
     * Kitchen Display (KDS): in-progress orders awaiting preparation/serving.
     * Both cashier and admin can read tickets; completing is a serving action.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 50), 1), 100);

        $query = PosOrder::inActiveBusiness()->where('kitchen_status', 'preparing')
            ->whereIn('status', ['paid', 'pending'])
            ->with('items', 'table:id,name');

        if ($request->has('station_id')) {
            $query->whereHas('kitchenTickets', fn ($q) => $q->where('kitchen_station_id', $request->input('station_id')));
        }

        $paginator = $query->latest()->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Kitchen tickets retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($o) => $this->present($o)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Mark an order as served — it drops out of the preparing queue.
     */
    public function complete(PosOrder $order)
    {
        if ($order->kitchen_status === 'served') {
            return response()->json([
                'success' => true,
                'message' => 'Order already served',
                'data' => $this->present($order),
            ]);
        }

        $order->kitchen_status = 'served';
        $order->served_at = now();
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order marked as served',
            'data' => $this->present($order->fresh()),
        ]);
    }

    /**
     * Generate / print a Kitchen Order Ticket for an order (station-wise).
     */
    public function generateKot(Request $request, PosOrder $order)
    {
        $data = $request->validate([
            'kitchen_station_id' => 'nullable|integer|exists:kitchen_stations,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $ticket = $this->restaurant->generateKot(
            $order,
            $data['kitchen_station_id'] ?? null,
            $request->user()->id,
            $data['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'KOT '.$ticket->kot_number.' generated',
            'data' => $this->presentKot($ticket->load('items', 'station', 'order')),
        ], 201);
    }

    /**
     * Re-print an existing KOT (bumps the reprint counter).
     */
    public function reprintKot(KitchenTicket $ticket)
    {
        $this->restaurant->reprintKot($ticket, (int) request()->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'KOT '.$ticket->kot_number.' reprinted',
            'data' => $this->presentKot($ticket->fresh('items', 'station', 'order')),
        ]);
    }

    /**
     * Advance a KOT's status (pending → preparing → ready → served, or cancelled).
     */
    public function kotStatus(Request $request, KitchenTicket $ticket)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', KitchenTicket::STATUSES),
        ]);

        $ticket->update(['status' => $data['status']]);

        // Mirror the status onto the ticket's order lines for the KDS.
        if ($data['status'] === 'served') {
            $ticket->items()->update(['status' => 'served']);
            PosOrderItem::whereIn('id', $ticket->items()->pluck('pos_order_item_id'))
                ->update(['kot_status' => 'served']);
        } elseif ($data['status'] === 'ready') {
            $ticket->items()->update(['status' => 'ready']);
            PosOrderItem::whereIn('id', $ticket->items()->pluck('pos_order_item_id'))
                ->update(['kot_status' => 'ready']);
        } elseif ($data['status'] === 'preparing') {
            $ticket->items()->update(['status' => 'preparing']);
            PosOrderItem::whereIn('id', $ticket->items()->pluck('pos_order_item_id'))
                ->whereNull('kot_status')
                ->update(['kot_status' => 'preparing']);
        }

        return response()->json([
            'success' => true,
            'message' => 'KOT status updated',
            'data' => $this->presentKot($ticket->fresh('items', 'station', 'order')),
        ]);
    }

    /**
     * Cancel an order line with a reason (soft-cancel; stock already sold).
     */
    public function cancelItem(Request $request, PosOrder $order, PosOrderItem $item)
    {
        if ((int) $item->pos_order_id !== (int) $order->id) {
            throw ValidationException::withMessages([
                'item' => 'This item does not belong to the given order.',
            ]);
        }

        $data = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $this->restaurant->cancelItem($item, $data['reason'], (int) $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Item cancelled',
            'data' => $this->present($order->fresh(['items', 'table:id,name'])),
        ]);
    }

    /**
     * List kitchen stations (station-wise KOT routing).
     */
    public function stations()
    {
        return response()->json([
            'success' => true,
            'message' => 'Kitchen stations retrieved',
            'data' => KitchenStation::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'sort_order' => $s->sort_order, 'is_active' => (bool) $s->is_active])
                ->values(),
        ]);
    }

    public function storeStation(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $station = KitchenStation::create([
            'name' => $data['name'],
            'business_type' => \App\Models\Setting::activeBusinessType(),
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Kitchen station created',
            'data' => ['id' => $station->id, 'name' => $station->name],
        ], 201);
    }

    public function updateStation(Request $request, KitchenStation $station)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $station->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Kitchen station updated',
            'data' => ['id' => $station->id, 'name' => $station->name],
        ]);
    }

    public function destroyStation(KitchenStation $station)
    {
        $station->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kitchen station deleted',
        ]);
    }

    private function present(PosOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'table' => $o->table ? ['id' => $o->table->id, 'name' => $o->table->name] : null,
            'order_type' => $o->order_type,
            'items' => $o->items->map(fn ($i) => [
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'kot_status' => $i->kot_status,
                'is_cancelled' => (bool) $i->is_cancelled,
            ])->values(),
            'items_count' => $o->items->where('is_cancelled', false)->sum('quantity'),
            'total' => $o->total,
            'status' => $o->status,
            'kitchen_status' => $o->kitchen_status,
            'created_at' => $o->created_at,
        ];
    }

    private function presentKot(KitchenTicket $t): array
    {
        return [
            'id' => $t->id,
            'kot_number' => $t->kot_number,
            'order_id' => $t->pos_order_id,
            'order_number' => $t->order?->order_number,
            'station' => $t->station ? ['id' => $t->station->id, 'name' => $t->station->name] : null,
            'status' => $t->status,
            'printed_at' => $t->printed_at,
            'printed_by' => $t->printed_by,
            'reprinted_count' => $t->reprinted_count,
            'last_reprinted_at' => $t->last_reprinted_at,
            'notes' => $t->notes,
            'items' => $t->items->map(fn ($i) => [
                'id' => $i->id,
                'pos_order_item_id' => $i->pos_order_item_id,
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'notes' => $i->notes,
                'status' => $i->status,
            ])->values(),
        ];
    }
}
