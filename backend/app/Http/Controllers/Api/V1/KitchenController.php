<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\KitchenStation;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Services\AuditService;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitchenController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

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
            ->with(['items.modifiers', 'table:id,name,code', 'waiter:id,name', 'kitchenTickets.station']);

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
        $this->assertInActiveBusiness($order);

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

        // Close the open KOT tickets for this order so the kitchen queue (and
        // the POS "order ready" feed) stays in sync with the KDS.
        $openTicketIds = $order->kitchenTickets()
            ->whereIn('status', ['pending', 'preparing', 'ready'])
            ->pluck('id');
        if ($openTicketIds->isNotEmpty()) {
            $order->kitchenTickets()->whereIn('id', $openTicketIds)->update(['status' => 'served']);
            KitchenTicketItem::whereIn('kitchen_ticket_id', $openTicketIds)->update(['status' => 'served']);
        }
        $order->items()->whereIn('kot_status', ['pending', 'preparing', 'ready'])->update(['kot_status' => 'served']);

        return response()->json([
            'success' => true,
            'message' => 'Order marked as served',
            'data' => $this->present($order->fresh(['items.modifiers', 'table:id,name,code', 'waiter:id,name', 'kitchenTickets.station'])),
        ]);
    }

    /**
     * Generate / print Kitchen Order Tickets for an order (station-wise, per
     * item). Idempotent: a retried send with the same `kot_key` never duplicates.
     */
    public function generateKot(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'kitchen_station_id' => 'nullable|integer|exists:kitchen_stations,id',
            'notes' => 'nullable|string|max:1000',
            'kot_key' => 'nullable|string|max:64',
        ]);

        $tickets = $this->restaurant->generateKots(
            $order,
            $data['kitchen_station_id'] ?? null,
            $request->user()->id,
            $data['notes'] ?? null,
            $data['kot_key'] ?? null
        );

        foreach ($tickets as $ticket) {
            app(AuditService::class)->log(
                'kitchen.kot_generated',
                $request->user()->id,
                ['order' => $order->order_number, 'kot' => $ticket->kot_number, 'station' => $ticket->kitchen_station_id],
                'KOT '.$ticket->kot_number.' generated',
                PosOrder::class,
                $order->id
            );
        }

        // Multi-station sends return every ticket; a single ticket keeps the
        // historical shape so existing callers/tests are unaffected.
        $data = $tickets->map(fn ($t) => $this->presentKot($t->load('items', 'station', 'order')))->values();

        return response()->json([
            'success' => true,
            'message' => $tickets->count() === 1
                ? 'KOT '.$tickets->first()->kot_number.' generated'
                : $tickets->count().' KOTs generated',
            'data' => $tickets->count() === 1 ? $data->first() : ['tickets' => $data],
        ], 201);
    }

    /**
     * Re-print an existing KOT (bumps the reprint counter).
     */
    public function reprintKot(KitchenTicket $ticket)
    {
        if ($ticket->order) {
            $this->assertInActiveBusiness($ticket->order);
        }

        $this->restaurant->reprintKot($ticket, (int) request()->user()->id);

        app(AuditService::class)->log(
            'kitchen.kot_reprinted',
            request()->user()->id,
            ['kot' => $ticket->kot_number, 'reprinted_count' => $ticket->fresh()->reprinted_count],
            'KOT '.$ticket->kot_number.' reprinted',
            KitchenTicket::class,
            $ticket->id
        );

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
        if ($ticket->order) {
            $this->assertInActiveBusiness($ticket->order);
        }

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', KitchenTicket::STATUSES),
        ]);

        $updates = ['status' => $data['status']];
        if ($data['status'] === 'preparing' && ! $ticket->started_at) {
            $updates['started_at'] = now();
        }
        if ($data['status'] === 'ready' && ! $ticket->ready_at) {
            $updates['ready_at'] = now();
        }
        // Ticket, audit row and mirrored order-line statuses commit together.
        DB::transaction(function () use ($ticket, $updates, $data) {
            $ticket->update($updates);

            app(AuditService::class)->log(
                'kitchen.kot_status',
                request()->user()->id,
                ['kot' => $ticket->kot_number, 'status' => $data['status']],
                'KOT '.$ticket->kot_number.' → '.$data['status'],
                KitchenTicket::class,
                $ticket->id
            );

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
        });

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
        $this->assertInActiveBusiness($order);

        if ((int) $item->pos_order_id !== (int) $order->id) {
            throw ValidationException::withMessages([
                'item' => 'This item does not belong to the given order.',
            ]);
        }

        $data = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $this->restaurant->cancelItem($item, $data['reason'], (int) $request->user()->id, $order->branch_id);

        app(AuditService::class)->log(
            'kitchen.item_cancelled',
            $request->user()->id,
            ['order' => $order->order_number, 'item' => $item->product_name, 'reason' => $data['reason']],
            'Item cancelled: '.$item->product_name,
            PosOrder::class,
            $order->id
        );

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
            'data' => KitchenStation::where('is_active', true)
                ->where(\App\Models\Setting::activeBusinessScope())
                ->orderBy('sort_order')->orderBy('name')->get()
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
        $this->assertInActiveBusiness($station);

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
        $this->assertInActiveBusiness($station);

        $station->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kitchen station deleted',
        ]);
    }

    /**
     * Bulk kitchen-station actions (admin). Scoped to the active business type.
     * Supported: delete, activate, deactivate, edit (name / sort_order / is_active).
     */
    public function bulkStations(Request $request)
    {
        return $this->bulkAction($request, KitchenStation::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'name' => ['type' => 'string'],
                'sort_order' => ['type' => 'number'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'kitchen stations');
    }

    private function present(PosOrder $o): array
    {
        $elapsed = null;
        if ($o->kot_printed_at) {
            $elapsed = now()->diffInMinutes($o->kot_printed_at, true);
        } elseif ($o->created_at) {
            $elapsed = now()->diffInMinutes($o->created_at, true);
        }

        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'table' => $o->table ? ['id' => $o->table->id, 'name' => $o->table->name, 'code' => $o->table->code] : null,
            'order_type' => $o->order_type,
            'guests_count' => $o->guests_count,
            'waiter' => $o->waiter ? ['id' => $o->waiter->id, 'name' => $o->waiter->name] : null,
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'kot_status' => $i->kot_status,
                'course' => $i->course,
                'seat_number' => $i->seat_number,
                'is_cancelled' => (bool) $i->is_cancelled,
                'cancellation_reason' => $i->cancellation_reason,
                'modifiers' => $i->modifiers->map(fn ($m) => [
                    'group_name' => $m->group_name,
                    'option_name' => $m->option_name,
                ])->values(),
            ])->values(),
            'items_count' => $o->items->where('is_cancelled', false)->sum('quantity'),
            'total' => $o->total,
            'status' => $o->status,
            'priority' => $o->priority ?: 'normal',
            'channel' => $o->channel ?: 'pos',
            'kitchen_status' => $o->kitchen_status,
            'elapsed_minutes' => $elapsed,
            'created_at' => $o->created_at,
            'kitchen_tickets' => ($o->relationLoaded('kitchenTickets') ? $o->kitchenTickets : collect())
                ->map(fn (KitchenTicket $t) => [
                    'id' => $t->id,
                    'kot_number' => $t->kot_number,
                    'status' => $t->status,
                    'station' => $t->station ? ['id' => $t->station->id, 'name' => $t->station->name] : null,
                    'reprinted_count' => (int) $t->reprinted_count,
                ])->values(),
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
            'priority' => $t->priority ?: 'normal',
            'printed_at' => $t->printed_at,
            'printed_by' => $t->printed_by,
            'reprinted_count' => $t->reprinted_count,
            'last_reprinted_at' => $t->last_reprinted_at,
            'started_at' => $t->started_at?->toIso8601String(),
            'ready_at' => $t->ready_at?->toIso8601String(),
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
