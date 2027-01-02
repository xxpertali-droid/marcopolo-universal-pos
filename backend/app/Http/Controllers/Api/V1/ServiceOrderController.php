<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ServiceOrder;
use App\Models\Setting;
use App\Services\SaleFromItemsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Service orders for the GENERAL business vertical.
 *
 * A service order bills a service job (fixed / hourly / recurring). It carries
 * its own line items and converts to a real POS order (invoice) on completion.
 * Service lines never deduct physical inventory; only a line that references a
 * tracked product (a part/consumable) does. Financial totals are computed
 * server-side so a client can never under-bill.
 */
class ServiceOrderController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $query = ServiceOrder::with('customer:id,name')
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('service_type'), fn ($q) => $q->where('service_type', $request->string('service_type')))
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Service orders retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn (ServiceOrder $o) => $this->present($o)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(ServiceOrder $serviceOrder)
    {
        $this->assertInActiveBusiness($serviceOrder);

        return response()->json([
            'success' => true,
            'message' => 'Service order retrieved',
            'data' => $this->present($serviceOrder->load('customer:id,name', 'serviceProduct:id,name')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePayload($request, false);

        try {
            [$items, $subtotal, $discount, $tax, $total] = $this->compute($data);
            $serviceOrder = ServiceOrder::create([
                'order_number' => $this->nextNumber(),
                'business_type' => Setting::activeBusinessType(),
                'customer_id' => $data['customer_id'] ?? null,
                'service_product_id' => $data['service_product_id'] ?? null,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'service_type' => $data['service_type'],
                'rate' => $data['rate'] ?? 0,
                'hours' => $data['hours'] ?? null,
                'quantity' => $data['quantity'] ?? 1,
                'items' => $items,
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'technician' => $data['technician'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'status' => 'open',
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Service order created',
            'data' => $this->present($serviceOrder->load('customer:id,name')),
        ], 201);
    }

    public function update(Request $request, ServiceOrder $serviceOrder)
    {
        $this->assertInActiveBusiness($serviceOrder);

        if (in_array($serviceOrder->status, ['invoiced', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => 'Invoiced or cancelled service orders cannot be edited.'], 422);
        }

        $data = $this->validatePayload($request, true);

        try {
            [$items, $subtotal, $discount, $tax, $total] = $this->compute($data, $serviceOrder);
            $serviceOrder->update([
                'customer_id' => $data['customer_id'] ?? $serviceOrder->customer_id,
                'service_product_id' => $data['service_product_id'] ?? $serviceOrder->service_product_id,
                'title' => $data['title'] ?? $serviceOrder->title,
                'description' => array_key_exists('description', $data) ? $data['description'] : $serviceOrder->description,
                'service_type' => $data['service_type'] ?? $serviceOrder->service_type,
                'rate' => $data['rate'] ?? $serviceOrder->rate,
                'hours' => array_key_exists('hours', $data) ? $data['hours'] : $serviceOrder->hours,
                'quantity' => $data['quantity'] ?? $serviceOrder->quantity,
                'items' => $items,
                'scheduled_at' => array_key_exists('scheduled_at', $data) ? $data['scheduled_at'] : $serviceOrder->scheduled_at,
                'technician' => array_key_exists('technician', $data) ? $data['technician'] : $serviceOrder->technician,
                'priority' => $data['priority'] ?? $serviceOrder->priority,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $serviceOrder->notes,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Service order updated',
            'data' => $this->present($serviceOrder->fresh('customer:id,name')),
        ]);
    }

    public function destroy(ServiceOrder $serviceOrder)
    {
        $this->assertInActiveBusiness($serviceOrder);

        if ($serviceOrder->status === 'invoiced') {
            return response()->json(['success' => false, 'message' => 'Invoiced service orders cannot be deleted.'], 422);
        }
        $serviceOrder->delete();

        return response()->json(['success' => true, 'message' => 'Service order deleted']);
    }

    /**
     * Lifecycle transition: open -> in_progress -> completed -> (cancelled).
     */
    public function status(Request $request, ServiceOrder $serviceOrder)
    {
        $this->assertInActiveBusiness($serviceOrder);

        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'in_progress', 'completed', 'cancelled'])],
        ]);
        $next = $data['status'];

        if ($serviceOrder->status === 'invoiced') {
            return response()->json(['success' => false, 'message' => 'Invoiced service orders cannot change status.'], 422);
        }

        $serviceOrder->update([
            'status' => $next,
            'completed_at' => $next === 'completed' ? now() : $serviceOrder->completed_at,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Service order marked '.$next,
            'data' => $this->present($serviceOrder->fresh('customer:id,name')),
        ]);
    }

    /**
     * Convert a completed service order into a real invoice (POS order).
     */
    public function convert(Request $request, ServiceOrder $serviceOrder)
    {
        $this->assertInActiveBusiness($serviceOrder);

        if ($serviceOrder->status === 'invoiced') {
            return response()->json(['success' => false, 'message' => 'This service order was already invoiced.'], 422);
        }
        if ($serviceOrder->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Only completed service orders can be invoiced.'], 422);
        }

        $data = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'card', 'mobile', 'credit', 'partial'])],
            'paid_amount' => 'nullable|numeric|min:0',
        ]);

        try {
            $order = DB::transaction(function () use ($request, $serviceOrder, $data) {
                $paidAmount = (float) $serviceOrder->total;
                $creditAmount = 0.0;
                if ($data['payment_method'] === 'credit') {
                    $paidAmount = 0;
                    $creditAmount = (float) $serviceOrder->total;
                } elseif ($data['payment_method'] === 'partial') {
                    $paidAmount = (float) $request->input('paid_amount', 0);
                    $creditAmount = round((float) $serviceOrder->total - $paidAmount, 2);
                }

                if ($creditAmount > 0 && ! $serviceOrder->customer_id) {
                    throw ValidationException::withMessages(['customer_id' => 'A customer is required for credit or partial payment.']);
                }

                $order = app(SaleFromItemsService::class)->create(
                    $this->orderLines($serviceOrder),
                    [
                        'payment_method' => $data['payment_method'],
                        'paid_amount' => $paidAmount,
                        'customer_id' => $serviceOrder->customer_id,
                        'user_id' => $request->user()->id,
                        'branch_id' => $request->user()->branch_id,
                        'business_type' => Setting::activeBusinessType(),
                        'source' => 'Service order '.$serviceOrder->order_number,
                    ]
                );

                $serviceOrder->update(['status' => 'invoiced', 'invoiced_order_id' => $order->id]);

                return $order;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Service order invoiced as '.$order->order_number,
            'data' => $order->load('items'),
        ], 201);
    }

    /**
     * The normalized invoice lines for a service order. A service line (no
     * product, or a non-inventory service) is never stock-checked; a line that
     * references a tracked product is.
     */
    private function orderLines(ServiceOrder $serviceOrder): array
    {
        $lines = [];
        foreach ($serviceOrder->items ?? [] as $item) {
            $lines[] = [
                'product_id' => $item['product_id'] ?? null,
                'title' => $item['title'] ?? $item['name'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'] ?? 0,
            ];
        }

        if (empty($lines)) {
            $lines[] = [
                'product_id' => $serviceOrder->service_product_id,
                'title' => $serviceOrder->title,
                'quantity' => $serviceOrder->quantity ?? 1,
                'unit_price' => $serviceOrder->rate ?? 0,
            ];
        }

        return $lines;
    }

    private function validatePayload(Request $request, bool $updating): array
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'service_product_id' => 'nullable|integer|exists:products,id',
            'title' => $updating ? 'sometimes|string|max:200' : 'required|string|max:200',
            'description' => 'nullable|string|max:2000',
            'service_type' => ['nullable', Rule::in(ServiceOrder::SERVICE_TYPES)],
            'rate' => 'nullable|numeric|min:0',
            'hours' => 'nullable|numeric|min:0|max:100000',
            'quantity' => 'nullable|numeric|min:0.01|max:1000000',
            'items' => 'nullable|array',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.title' => 'nullable|string|max:200',
            'items.*.quantity' => 'required|numeric|min:0.01|max:1000000',
            'items.*.unit_price' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'scheduled_at' => 'nullable|date',
            'technician' => 'nullable|string|max:150',
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'notes' => 'nullable|string|max:2000',
        ]);

        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);
        if (! empty($data['service_product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['service_product_id']);
        }
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }

    /**
     * Build the line items + totals. Server-side computation: the client sends
     * only quantities/prices, never a total.
     */
    private function compute(array $data, ?ServiceOrder $existing = null): array
    {
        $items = [];
        $subtotal = 0.0;

        if (! empty($data['items'])) {
            foreach ($data['items'] as $line) {
                $qty = (float) $line['quantity'];
                $price = (float) $line['unit_price'];
                $subtotal += $price * $qty;
                $items[] = [
                    'product_id' => $line['product_id'] ?? null,
                    'title' => $line['title'] ?? null,
                    'name' => $line['title'] ?? null,
                    'quantity' => $qty,
                    'unit_price' => round($price, 2),
                    'line_total' => round($price * $qty, 2),
                ];
            }
        } else {
            // An hourly service defaults its quantity to the billed hours;
            // otherwise the explicit quantity (or 1) is used.
            $isHourly = ($data['service_type'] ?? $existing?->service_type ?? 'fixed') === 'hourly';
            $qty = (float) ($data['quantity']
                ?? ($isHourly ? ($data['hours'] ?? $existing?->hours) : null)
                ?? ($existing?->quantity ?? 1));
            $price = (float) ($data['rate'] ?? ($existing?->rate ?? 0));
            $subtotal = $price * $qty;
            $items[] = [
                'product_id' => $data['service_product_id'] ?? ($existing?->service_product_id ?? null),
                'title' => $data['title'] ?? ($existing?->title ?? null),
                'name' => $data['title'] ?? ($existing?->title ?? null),
                'quantity' => $qty,
                'unit_price' => round($price, 2),
                'line_total' => round($price * $qty, 2),
            ];
        }

        $discount = round((float) ($data['discount'] ?? 0), 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the subtotal.']);
        }

        $taxable = round($subtotal - $discount, 2);
        $tax = round($taxable * Setting::taxRate(), 2);
        $total = round($taxable + $tax, 2);

        return [$items, round($subtotal, 2), $discount, $tax, $total];
    }

    private function nextNumber(): string
    {
        $last = ServiceOrder::latest('id')->first();
        $n = $last ? ((int) substr($last->order_number, 3)) + 1 : 2001;

        return 'SO-'.$n;
    }

    private function present(ServiceOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'business_type' => $o->business_type,
            'customer_id' => $o->customer_id,
            'customer' => $o->customer?->name,
            'service_product_id' => $o->service_product_id,
            'service' => $o->serviceProduct?->name,
            'title' => $o->title,
            'description' => $o->description,
            'service_type' => $o->service_type,
            'rate' => $o->rate,
            'hours' => $o->hours,
            'quantity' => $o->quantity,
            'items' => $o->items ?? [],
            'scheduled_at' => $o->scheduled_at,
            'completed_at' => $o->completed_at,
            'technician' => $o->technician,
            'priority' => $o->priority,
            'status' => $o->status,
            'subtotal' => $o->subtotal,
            'discount_amount' => $o->discount_amount,
            'tax' => $o->tax,
            'total' => $o->total,
            'invoiced_order_id' => $o->invoiced_order_id,
            'notes' => $o->notes,
            'created_at' => $o->created_at,
        ];
    }
}
