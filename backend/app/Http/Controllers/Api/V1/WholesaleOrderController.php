<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\SalesOrder;
use App\Models\SalesOrderShipment;
use App\Models\Setting;
use App\Services\AuditService;
use App\Services\Wholesale\WholesaleDistributionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Wholesale sales orders and the fulfilment chain (allocation → picking →
 * packing → dispatch → delivery → invoice), including partial fulfilment and
 * backorders.
 */
class WholesaleOrderController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private WholesaleDistributionService $distribution) {}

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 25), 1), 100);

        $query = SalesOrder::with('customer:id,name,phone', 'salesman:id,name', 'warehouse:id,name')
            ->withCount('items')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('salesman_id'), fn ($q) => $q->where('salesman_id', $request->integer('salesman_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('order_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('order_date', '<=', $request->string('to')))
            ->orderByDesc('id');

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Sales orders retrieved',
            'data' => [
                'items' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(SalesOrder $order)
    {
        $this->assertOwns($order);

        $order->load('customer:id,name,phone,balance,credit_limit,credit_due_days,credit_hold', 'salesman:id,name', 'warehouse:id,name', 'items.product:id,name,sku', 'shipments.items');

        return response()->json([
            'success' => true,
            'message' => 'Sales order retrieved',
            'data' => [
                'order' => $order,
                'availability' => $this->distribution->availability($order),
                'backordered' => $order->items->some(fn ($i) => $i->remainingQuantity() > 0),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateOrder($request);

        $order = $this->distribution->createOrder($data, $request->user()->id);

        app(AuditService::class)->log('wholesale.sales_order.created', $request->user()->id, [
            'order_number' => $order->order_number,
        ], 'Wholesale sales order created', SalesOrder::class, $order->id);

        return response()->json(['success' => true, 'message' => 'Sales order created', 'data' => $order], 201);
    }

    /**
     * Salesman order: same as store but requires a salesman_id (field order
     * capture).
     */
    public function storeSalesmanOrder(Request $request)
    {
        $data = $this->validateOrder($request, true);
        $order = $this->distribution->createOrder($data, $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Salesman order created', 'data' => $order], 201);
    }

    public function confirm(SalesOrder $order)
    {
        $this->assertOwns($order);
        $order = $this->distribution->confirm($order);

        return response()->json(['success' => true, 'message' => 'Sales order confirmed', 'data' => $order]);
    }

    public function cancel(SalesOrder $order)
    {
        $this->assertOwns($order);

        try {
            $order = $this->distribution->cancelOrder($order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Sales order cancelled', 'data' => $order]);
    }

    public function availability(SalesOrder $order)
    {
        $this->assertOwns($order);
        $order->load('items.product');

        return response()->json([
            'success' => true,
            'message' => 'Stock availability',
            'data' => $this->distribution->availability($order),
        ]);
    }

    public function shipments(Request $request)
    {
        $rows = SalesOrderShipment::with('order:id,order_number,customer_id', 'order.customer:id,name', 'warehouse:id,name', 'vehicle:id,name,plate_number', 'items.product:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('sales_order_id'), fn ($q) => $q->where('sales_order_id', $request->integer('sales_order_id')))
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'message' => 'Shipments retrieved', 'data' => $rows]);
    }

    public function storeShipment(Request $request, SalesOrder $order)
    {
        $this->assertOwns($order);

        $data = $request->validate([
            'warehouse_id' => 'nullable|integer|exists:branches,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'driver_name' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.sales_order_item_id' => 'required_with:items|integer',
            'items.*.quantity' => 'required_with:items|numeric|gt:0',
            'items.*.batch_id' => 'nullable|integer|exists:product_batches,id',
        ]);

        $shipment = $this->distribution->createShipment($order, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Shipment created (allocated for picking)',
            'data' => $shipment->load('items.product:id,name', 'order:id,order_number,status', 'warehouse:id,name', 'vehicle:id,name,plate_number'),
        ], 201);
    }

    public function updateShipment(Request $request, SalesOrderShipment $shipment)
    {
        $this->assertOwnsShipment($shipment);
        $data = $request->validate([
            'status' => ['required', Rule::in(SalesOrderShipment::STATUSES)],
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'driver_name' => 'nullable|string|max:120',
        ]);

        $shipment = $this->distribution->advanceShipment($shipment, $data['status'], $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Shipment moved to '.$data['status'],
            'data' => $shipment,
        ]);
    }

    public function backorders()
    {
        return response()->json([
            'success' => true,
            'message' => 'Backorders',
            'data' => $this->distribution->backorders(),
        ]);
    }

    /**
     * Convert a wholesale quotation into a confirmed sales order (the
     * distribution workflow starts here).
     */
    public function quotationToOrder(Request $request, \App\Models\Quotation $quotation)
    {
        if ($quotation->business_type && $quotation->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This quotation belongs to another business type.');
        }
        if ($quotation->status === 'converted') {
            return response()->json(['success' => false, 'message' => 'This quotation was already converted.'], 422);
        }
        if (! $quotation->customer_id) {
            return response()->json(['success' => false, 'message' => 'A quotation without a customer cannot become a sales order.'], 422);
        }

        $items = collect($quotation->items ?? [])->map(fn ($i) => [
            'product_id' => (int) $i['product_id'],
            'quantity' => (float) $i['quantity'],
            'unit_price' => (float) $i['unit_price'],
        ])->all();

        if (empty($items)) {
            return response()->json(['success' => false, 'message' => 'The quotation has no items.'], 422);
        }

        try {
            $order = $this->distribution->createOrder([
                'customer_id' => $quotation->customer_id,
                'notes' => $quotation->notes,
                'discount_amount' => (float) $quotation->discount_amount,
                'tax' => (float) $quotation->tax,
                'confirm' => true,
                'items' => $items,
            ], $request->user()->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        $quotation->update(['status' => 'converted']);

        return response()->json([
            'success' => true,
            'message' => 'Quotation converted to sales order '.$order->order_number,
            'data' => $order->load('items', 'customer:id,name'),
        ], 201);
    }

    /**
     * Raise a delivery challan from a shipment (bilty / transport / vehicle
     * details come from the shipment + its order).
     */
    public function shipmentChallan(Request $request, SalesOrderShipment $shipment)
    {
        $this->assertOwnsShipment($shipment);

        $data = $request->validate([
            'transport_name' => 'nullable|string|max:120',
            'bilty_number' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:500',
        ]);

        $shipment->load('items.orderItem', 'order.customer', 'vehicle');
        $order = $shipment->order;
        $customer = $order?->customer;

        $challan = \Illuminate\Support\Facades\DB::transaction(function () use ($shipment, $order, $customer, $data, $request) {
            $challan = \App\Models\DeliveryChallan::create([
                'challan_number' => 'CHL-'.now()->format('ymd').'-S'.$shipment->id,
                'pos_order_id' => $shipment->pos_order_id ?? $order?->pos_order_id,
                'customer_id' => $order?->customer_id,
                'customer_name' => $customer?->name ?? 'Customer',
                'customer_phone' => $customer?->phone,
                'route_id' => $customer?->route_id,
                'salesman_id' => $order?->salesman_id ?? $customer?->salesman_id,
                'transport_name' => $data['transport_name'] ?? null,
                'bilty_number' => $data['bilty_number'] ?? null,
                'vehicle_number' => $shipment->vehicle?->plate_number,
                'status' => \App\Models\DeliveryChallan::DISPATCHED,
                'dispatched_at' => $shipment->dispatched_at ?? now(),
                'notes' => $data['notes'] ?? $shipment->notes,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($shipment->items as $line) {
                $qty = round((float) $line->quantity, 3);
                $price = (float) ($line->orderItem?->unit_price ?? 0);
                $challan->items()->create([
                    'product_id' => $line->product_id,
                    'product_name' => $line->orderItem?->product_name ?? $line->product?->name ?? 'Item',
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total' => round($qty * $price, 2),
                ]);
            }
            $challan->recomputeTotals();

            return $challan;
        });

        return response()->json([
            'success' => true,
            'message' => 'Delivery challan issued',
            'data' => $challan->load('items', 'customer:id,name', 'route:id,name', 'salesman:id,name'),
        ], 201);
    }

    private function validateOrder(Request $request, bool $requireSalesman = false): array
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'salesman_id' => ($requireSalesman ? 'required' : 'nullable').'|integer|exists:salesmen,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'order_date' => 'nullable|date',
            'required_date' => 'nullable|date',
            'discount_amount' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'confirm' => 'sometimes|boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.discount_amount' => 'nullable|numeric|min:0',
            'items.*.batch_id' => 'nullable|integer|exists:product_batches,id',
        ]);

        $this->assertCustomerIdInActiveBusiness((int) $data['customer_id']);
        if (! empty($data['salesman_id'])) {
            $salesman = \App\Models\Salesman::find($data['salesman_id']);
            if ($salesman) {
                $this->assertInActiveBusiness($salesman);
            }
        }
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }

    private function assertOwns(SalesOrder $order): void
    {
        if ($order->business_type && $order->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This sales order belongs to another business type.');
        }
    }

    private function assertOwnsShipment(SalesOrderShipment $shipment): void
    {
        if ($shipment->business_type && $shipment->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This shipment belongs to another business type.');
        }
    }
}
