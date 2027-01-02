<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CakeOrder;
use App\Models\CakeOrderPayment;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CakeOrderController extends Controller
{
    use GuardsBusinessType;
    /**
     * Cake orders (optionally filtered by status / date range — feeds the order
     * calendar and the list view).
     */
    public function index(Request $request)
    {
        $query = CakeOrder::with('customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('from')) {
            $query->whereDate('delivery_date', '>=', $request->input('from'));
        }
        if ($request->has('to')) {
            $query->whereDate('delivery_date', '<=', $request->input('to'));
        }

        $orders = $query->orderBy('delivery_date')->orderBy('delivery_time')->limit(500)->get();

        return response()->json([
            'success' => true,
            'message' => 'Cake orders retrieved',
            'data' => $orders->map(fn ($o) => $this->present($o))->values(),
        ]);
    }

    public function show(CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        return response()->json([
            'success' => true,
            'message' => 'Cake order retrieved',
            'data' => $this->present($cakeOrder->load('payments.creator:id,name', 'customer:id,name,phone')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateOrder($request);
        $this->assertCustomerForOrder($data);

        $order = CakeOrder::create(array_merge($data, [
            'order_number' => $this->nextOrderNumber(),
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()->id,
            'status' => 'new',
        ]));

        $order->recomputeBalance();

        return response()->json([
            'success' => true,
            'message' => 'Cake order created',
            'data' => $this->present($order->fresh('payments')),
        ], 201);
    }

    /**
     * Create a production order for a cake order (scheduling its bake).
     * A cake order can only be scheduled once.
     */
    public function scheduleProduction(Request $request, CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        if ($cakeOrder->status === 'cancelled') {
            throw ValidationException::withMessages(['order' => 'A cancelled cake order cannot be scheduled.']);
        }
        if ($cakeOrder->production_order_id) {
            throw ValidationException::withMessages(['order' => 'This cake order already has a production order.']);
        }

        $data = $request->validate([
            'recipe_id' => 'required|integer|exists:recipes,id',
            'planned_qty' => 'nullable|numeric|gt:0',
            'oven_id' => 'nullable|integer|exists:ovens,id',
            'scheduled_date' => 'nullable|date',
        ]);

        $recipe = \App\Models\Recipe::with('ingredients', 'product')->findOrFail($data['recipe_id']);
        if ($recipe->product !== null) {
            $this->assertProductInActiveBusiness($recipe->product);
        }
        if (! empty($data['oven_id'])) {
            $this->assertInActiveBusiness(\App\Models\Oven::findOrFail($data['oven_id']));
        }

        $order = app(\App\Services\ProductionEngineService::class)->createOrder(
            $recipe,
            (float) ($data['planned_qty'] ?? 1),
            (int) $request->user()->id,
            [
                'oven_id' => $data['oven_id'] ?? null,
                'scheduled_date' => $data['scheduled_date'] ?? $cakeOrder->delivery_date?->toDateString(),
                'source_cake_order_id' => $cakeOrder->id,
                'notes' => "For cake order {$cakeOrder->order_number}",
            ]
        );

        $cakeOrder->update([
            'production_order_id' => $order->id,
            'status' => $cakeOrder->status === 'new' ? 'in_production' : $cakeOrder->status,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cake order scheduled for production',
            'data' => [
                'cake_order' => $this->present($cakeOrder->fresh('payments')),
                'production_order' => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => $order->status,
                    'planned_qty' => (float) $order->planned_qty,
                    'scheduled_date' => $order->scheduled_date?->toDateString(),
                ],
            ],
        ], 201);
    }

    public function update(Request $request, CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        $data = $this->validateOrder($request, $cakeOrder);
        $this->assertCustomerForOrder($data);

        // A reference photo may be uploaded separately (see storePhoto); only a
        // plain string path is accepted here.
        $cakeOrder->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Cake order updated',
            'data' => $this->present($cakeOrder->fresh('payments')),
        ]);
    }

    /**
     * Upload the reference (design) photo for a cake order.
     */
    public function storePhoto(Request $request, CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        $request->validate([
            'reference_photo' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        if ($cakeOrder->reference_photo) {
            \Storage::disk('public')->delete($cakeOrder->reference_photo);
        }
        $path = $request->file('reference_photo')->store('cake-orders', 'public');
        $cakeOrder->update(['reference_photo' => $path]);

        return response()->json([
            'success' => true,
            'message' => 'Reference photo uploaded',
            'data' => ['reference_photo' => $cakeOrder->reference_photo, 'url' => asset('storage/'.$path)],
        ]);
    }

    /**
     * Advance / final / refund payment — the balance is recomputed so the
     * remaining amount is always correct.
     */
    public function addPayment(Request $request, CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        if ($cakeOrder->status === 'cancelled') {
            throw ValidationException::withMessages([
                'order' => 'A cancelled order cannot receive a payment.',
            ]);
        }

        $data = $request->validate([
            'type' => 'required|in:'.implode(',', CakeOrderPayment::TYPES),
            'amount' => 'required|numeric|gt:0',
            'payment_method' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:500',
        ]);

        // A final payment must settle the balance (no over-payment).
        $balance = (float) $cakeOrder->balance_due;
        if ($data['type'] === 'final' && (float) $data['amount'] > $balance) {
            throw ValidationException::withMessages([
                'amount' => 'The final payment exceeds the remaining balance ('.$balance.').',
            ]);
        }

        CakeOrderPayment::create([
            'cake_order_id' => $cakeOrder->id,
            'type' => $data['type'],
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'] ?? 'cash',
            'paid_at' => now(),
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        $cakeOrder->recomputeBalance();

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded',
            'data' => $this->present($cakeOrder->fresh('payments.creator:id,name')),
        ]);
    }

    /**
     * Advance the order status (new → in_production → ready → delivered, or
     * cancelled). Delivering requires the balance to be settled.
     */
    public function status(Request $request, CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', CakeOrder::STATUSES),
        ]);

        if ($data['status'] === 'delivered' && (float) $cakeOrder->balance_due > 0) {
            throw ValidationException::withMessages([
                'status' => 'The balance ('.$cakeOrder->balance_due.') must be collected before delivery.',
            ]);
        }

        $cakeOrder->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Cake order status updated',
            'data' => $this->present($cakeOrder->fresh('payments')),
        ]);
    }

    public function destroy(CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);
        $cakeOrder->delete();

        return response()->json([
            'success' => true,
            'message' => 'Cake order deleted',
        ]);
    }

    /**
     * The data needed to print the order slip (all detail + payment history).
     */
    public function printSlip(CakeOrder $cakeOrder)
    {
        $this->assertInActiveBusiness($cakeOrder);

        return response()->json([
            'success' => true,
            'message' => 'Order slip',
            'data' => $this->present($cakeOrder->load('payments.creator:id,name', 'customer:id,name,phone')),
        ]);
    }

    /**
     * Reject linking the order to a customer explicitly owned by another
     * business type (untagged customers belong everywhere — safe migration).
     */
    private function assertCustomerForOrder(array $data): void
    {
        if (empty($data['customer_id'])) {
            return;
        }

        $customer = \App\Models\Customer::find($data['customer_id']);
        if ($customer) {
            $this->assertCustomerInActiveBusiness($customer);
        }
    }

    private function validateOrder(Request $request, ?CakeOrder $order = null): array
    {
        return $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'flavour' => 'required|string|max:150',
            'size' => 'nullable|string|max:60',
            'filling' => 'nullable|string|max:120',
            'toppings' => 'nullable|string|max:2000',
            'decoration_instructions' => 'nullable|string|max:2000',
            'weight_kg' => 'nullable|numeric|gt:0',
            'design_notes' => 'nullable|string|max:2000',
            'cake_message' => 'nullable|string|max:500',
            'reference_photo' => 'nullable|string|max:255',
            'fulfilment' => 'nullable|in:pickup,delivery',
            'delivery_date' => 'required|date',
            'delivery_time' => 'nullable|date_format:H:i',
            'delivery_address' => 'nullable|string|max:1000',
            'scheduled_for' => 'nullable|date',
            'is_wholesale' => 'nullable|boolean',
            'total_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);
    }

    private function nextOrderNumber(): string
    {
        $base = 'CK-'.now()->format('ymd');
        $n = 0;
        while (CakeOrder::where('order_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function present(CakeOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'customer' => $o->customer ? ['id' => $o->customer->id, 'name' => $o->customer->name, 'phone' => $o->customer->phone] : null,
            'customer_name' => $o->customer_name,
            'customer_phone' => $o->customer_phone,
            'flavour' => $o->flavour,
            'size' => $o->size,
            'filling' => $o->filling,
            'toppings' => $o->toppings,
            'decoration_instructions' => $o->decoration_instructions,
            'weight_kg' => $o->weight_kg,
            'design_notes' => $o->design_notes,
            'cake_message' => $o->cake_message,
            'reference_photo' => $o->reference_photo,
            'reference_photo_url' => $o->reference_photo ? asset('storage/'.$o->reference_photo) : null,
            'fulfilment' => $o->fulfilment,
            'delivery_date' => $o->delivery_date?->toDateString(),
            'delivery_time' => $o->delivery_time?->format('H:i'),
            'delivery_address' => $o->delivery_address,
            'scheduled_for' => $o->scheduled_for,
            'is_wholesale' => (bool) $o->is_wholesale,
            'production_order_id' => $o->production_order_id,
            'status' => $o->status,
            'total_price' => $o->total_price,
            'advance_paid' => $o->advance_paid,
            'balance_due' => $o->balance_due,
            'notes' => $o->notes,
            'payments' => $o->relationLoaded('payments') ? $o->payments->map(fn ($p) => [
                'id' => $p->id,
                'type' => $p->type,
                'amount' => $p->amount,
                'payment_method' => $p->payment_method,
                'paid_at' => $p->paid_at,
                'by' => $p->relationLoaded('creator') ? $p->creator?->name : null,
            ])->values() : [],
            'created_at' => $o->created_at,
        ];
    }
}
