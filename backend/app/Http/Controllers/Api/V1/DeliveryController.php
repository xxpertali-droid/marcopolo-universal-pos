<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\PosOrder;
use App\Models\Rider;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DeliveryController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    /**
     * Delivery list (optionally filtered by status / source).
     */
    public function index(Request $request)
    {
        $query = Delivery::with('rider', 'posOrder:id,order_number,total,status,order_type')
            ->whereHas('posOrder', fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(Setting::activeBusinessScope())));

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('source')) {
            $query->where('source', $request->input('source'));
        }

        $deliveries = $query->latest()->limit(200)->get();

        return response()->json([
            'success' => true,
            'message' => 'Deliveries retrieved',
            'data' => $deliveries->map(fn ($d) => $this->present($d))->values(),
        ]);
    }

    /**
     * Create / assign a delivery for a POS order.
     *
     * A `source` of pos|foodpanda|ubereats|online|phone is accepted; for an
     * external-platform order (foodpanda/online) the rider is optional and the
     * delivery is recorded as integration-ready (no in-house dispatch required).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'pos_order_id' => 'required|integer|exists:pos_orders,id',
            'rider_id' => 'nullable|integer|exists:riders,id',
            'source' => 'nullable|in:pos,foodpanda,ubereats,online,phone',
            'delivery_charge' => 'nullable|numeric|min:0',
            'rider_fee' => 'nullable|numeric|min:0',
            'delivery_address' => 'nullable|string|max:1000',
            'delivery_phone' => 'nullable|string|max:30',
            'customer_name' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:1000',
        ]);

        $order = PosOrder::findOrFail($data['pos_order_id']);

        // Ownership: a delivery record can only be created for an order of the
        // active business. A grocery order is never reachable from a
        // restaurant session (or vice versa) by guessing its ID.
        $this->assertInActiveBusiness($order);

        if ($order->order_type !== 'delivery') {
            throw ValidationException::withMessages([
                'pos_order_id' => 'Only a delivery order can have a delivery record.',
            ]);
        }

        if (Delivery::where('pos_order_id', $order->id)->exists()) {
            throw ValidationException::withMessages([
                'pos_order_id' => 'This order already has a delivery record.',
            ]);
        }

        $delivery = Delivery::create([
            'pos_order_id' => $order->id,
            'rider_id' => $data['rider_id'] ?? null,
            'source' => $data['source'] ?? 'pos',
            'customer_name' => $data['customer_name'] ?? $order->delivery_customer_name,
            'delivery_address' => $data['delivery_address'] ?? $order->delivery_address,
            'delivery_phone' => $data['delivery_phone'] ?? $order->delivery_phone,
            'delivery_charge' => $data['delivery_charge'] ?? $order->delivery_charge,
            'rider_fee' => $data['rider_fee'] ?? 0,
            'delivery_notes' => $data['notes'] ?? $order->delivery_note,
            'status' => ! empty($data['rider_id']) ? 'assigned' : 'pending',
        ]);

        if ($data['rider_id'] ?? null) {
            $delivery->assigned_at = now();
            $delivery->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Delivery recorded',
            'data' => $this->present($delivery->fresh('rider', 'posOrder')),
        ], 201);
    }

    /**
     * Transition a delivery's status (assigned → accepted → picked_up →
     * delivered, or cancelled). Updates the timestamps and frees the rider.
     */
    public function status(Request $request, Delivery $delivery)
    {
        // A delivery belongs to the business of its order; never mutate another
        // vertical's delivery by guessing its id.
        if ($delivery->posOrder) {
            $this->assertInActiveBusiness($delivery->posOrder);
        }

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', Delivery::STATUSES),
        ]);

        $next = $data['status'];
        if ($delivery->isTerminal()) {
            throw ValidationException::withMessages([
                'status' => 'This delivery is already '.$delivery->status.'.',
            ]);
        }

        $updates = ['status' => $next];
        $timestampField = match ($next) {
            'assigned' => 'assigned_at',
            'accepted' => 'accepted_at',
            'picked_up' => 'picked_up_at',
            'delivered' => 'delivered_at',
            default => null,
        };
        if ($timestampField) {
            $updates[$timestampField] = now();
        }

        $delivery->update($updates);

        // A delivered/cancelled delivery frees the rider for the next job.
        if (in_array($next, ['delivered', 'cancelled'], true) && $delivery->rider_id) {
            Rider::whereKey($delivery->rider_id)->update(['status' => 'available']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Delivery status updated',
            'data' => $this->present($delivery->fresh('rider', 'posOrder')),
        ]);
    }

    /**
     * Rider master — list (optionally only available riders).
     */
    public function riders(Request $request)
    {
        $query = Rider::where('is_active', true)
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->boolean('available_only')) {
            $query->where('status', 'available');
        }

        return response()->json([
            'success' => true,
            'message' => 'Riders retrieved',
            'data' => $query->orderBy('name')->get()->map(fn ($r) => $this->presentRider($r))->values(),
        ]);
    }

    public function storeRider(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
            'status' => 'nullable|in:'.implode(',', Rider::STATUSES),
            'vehicle_type' => 'nullable|string|max:50',
            'vehicle_number' => 'nullable|string|max:50',
        ]);

        $rider = Rider::create([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'status' => $data['status'] ?? 'available',
            'vehicle_type' => $data['vehicle_type'] ?? null,
            'vehicle_number' => $data['vehicle_number'] ?? null,
            'business_type' => Setting::activeBusinessType(),
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Rider created',
            'data' => $this->presentRider($rider),
        ], 201);
    }

    public function updateRider(Request $request, Rider $rider)
    {
        $this->assertInActiveBusiness($rider);

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
            'status' => 'nullable|in:'.implode(',', Rider::STATUSES),
            'vehicle_type' => 'nullable|string|max:50',
            'vehicle_number' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
        ]);

        $rider->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Rider updated',
            'data' => $this->presentRider($rider->fresh()),
        ]);
    }

    public function destroyRider(Rider $rider)
    {
        $this->assertInActiveBusiness($rider);
        $rider->delete();

        return response()->json([
            'success' => true,
            'message' => 'Rider deleted',
        ]);
    }

    /**
     * Bulk rider actions (admin), scoped to the active business type.
     * Supported: delete, activate, deactivate, edit (status / vehicle_type /
     * vehicle_number / phone).
     */
    public function bulkRiders(Request $request)
    {
        return $this->bulkAction($request, Rider::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'status' => ['type' => 'string'],
                'vehicle_type' => ['type' => 'string'],
                'vehicle_number' => ['type' => 'string'],
                'phone' => ['type' => 'string'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'riders');
    }

    private function present(Delivery $d): array
    {
        return [
            'id' => $d->id,
            'pos_order_id' => $d->pos_order_id,
            'order_number' => $d->posOrder?->order_number,
            'order_total' => $d->posOrder?->total,
            'rider' => $d->rider ? $this->presentRider($d->rider) : null,
            'source' => $d->source,
            'customer_name' => $d->customer_name,
            'delivery_address' => $d->delivery_address,
            'delivery_phone' => $d->delivery_phone,
            'delivery_charge' => $d->delivery_charge,
            'rider_fee' => $d->rider_fee,
            'status' => $d->status,
            'assigned_at' => $d->assigned_at,
            'accepted_at' => $d->accepted_at,
            'picked_up_at' => $d->picked_up_at,
            'delivered_at' => $d->delivered_at,
            'notes' => $d->delivery_notes,
        ];
    }

    private function presentRider(Rider $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'phone' => $r->phone,
            'status' => $r->status,
            'vehicle_type' => $r->vehicle_type,
            'vehicle_number' => $r->vehicle_number,
            'is_active' => (bool) $r->is_active,
        ];
    }
}
