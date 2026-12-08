<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CateringEventController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = CateringEvent::latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Catering events retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($e) => $this->present($e)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(CateringEvent $cateringEvent)
    {
        return response()->json([
            'success' => true,
            'message' => 'Catering event retrieved successfully',
            'data' => $this->present($cateringEvent),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateEvent($request);
        $this->assertMenuProductsActive($data['menu'] ?? []);
        $data['total'] = $this->resolveTotal($data);

        $event = CateringEvent::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Catering event created successfully',
            'data' => $this->present($event),
        ], 201);
    }

    public function update(Request $request, CateringEvent $cateringEvent)
    {
        $data = $this->validateEvent($request);
        $this->assertMenuProductsActive($data['menu'] ?? []);
        $data['total'] = $this->resolveTotal($data);

        $cateringEvent->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Catering event updated successfully',
            'data' => $this->present($cateringEvent->fresh()),
        ]);
    }

    public function destroy(CateringEvent $cateringEvent)
    {
        $cateringEvent->delete();

        return response()->json([
            'success' => true,
            'message' => 'Catering event deleted successfully',
        ]);
    }

    /**
     * Record an advance payment (never exceeds the event total).
     */
    public function advance(Request $request, CateringEvent $cateringEvent)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
        ]);

        $newPaid = min((float) $cateringEvent->total, (float) $cateringEvent->advance_paid + (float) $data['amount']);
        $cateringEvent->update(['advance_paid' => $newPaid]);

        return response()->json([
            'success' => true,
            'message' => 'Advance payment recorded',
            'data' => $this->present($cateringEvent->fresh()),
        ]);
    }

    /**
     * Convert a catering event into a POS order (sale) from its menu.
     */
    public function convert(Request $request, CateringEvent $cateringEvent)
    {
        $data = $request->validate([
            'payment_method' => 'nullable|in:card,cash,mobile,credit,partial',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $menu = $cateringEvent->menu ?? [];
        if (empty($menu)) {
            throw ValidationException::withMessages(['menu' => 'This event has no menu items to convert.']);
        }

        $user = $request->user();
        $branchId = $data['branch_id'] ?? $user->branch_id;

        // Concurrency-safe invoice number (row-locked sequence) + bounded retry
        // on collision — see InvoiceNumberService.
        $order = app(\App\Services\InvoiceNumberService::class)->withRetry(
            function (callable $allocateNumber) use ($cateringEvent, $menu, $user, $branchId, $data) {
                return DB::transaction(function () use ($cateringEvent, $menu, $user, $branchId, $data, $allocateNumber) {
            $orderNumber = $allocateNumber(); // allocated inside the transaction (no burn on rollback)
            $subtotal = 0.0;
            $lines = [];

            foreach ($menu as $item) {
                $product = Product::where('id', $item['product_id'] ?? null)
                    ->where('is_active', true)
                    ->firstOrFail();
                // Ownership: a converted order can only use the active business's products.
                $this->assertProductInActiveBusiness($product);

                $qty = (int) ($item['quantity'] ?? 1);
                if ($qty < 1) {
                    throw ValidationException::withMessages(['menu' => "Invalid quantity for {$product->name}."]);
                }
                if ($product->availableAt($branchId) < $qty) {
                    throw ValidationException::withMessages(['menu' => "Insufficient stock for {$product->name}."]);
                }

                $unit = isset($item['unit_price']) ? (float) $item['unit_price'] : (float) $product->selling_price;
                $line = round($unit * $qty, 2);
                $subtotal += $line;
                $lines[] = ['product' => $product, 'qty' => $qty, 'unit' => $unit, 'line' => $line];
            }

            $taxRate = Setting::taxRate();
            $tax = round($subtotal * $taxRate, 2);
            $total = round($subtotal + $tax, 2);
            $advance = (float) $cateringEvent->advance_paid;
            $paid = max(0, $total - $advance);

            $order = PosOrder::create([
                'order_number' => $orderNumber,
                'user_id' => $user->id,
                'customer_id' => null,
                'branch_id' => $branchId,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => 0,
                'total' => $total,
                'paid_amount' => $paid,
                'credit_amount' => 0,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'currency' => Setting::value('currency', 'PKR'),
                'status' => 'paid',
            ]);

            foreach ($lines as $line) {
                PosOrderItem::create([
                    'pos_order_id' => $order->id,
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'unit_price' => $line['unit'],
                    'quantity' => $line['qty'],
                    'line_total' => $line['line'],
                ]);

                $line['product']->adjustStock(-$line['qty'], 'sale', 'Catering event', $user->id, $branchId);
            }

            $cateringEvent->update(['status' => 'confirmed']);

            return $order->load('items');
                });
            }
        );

        return response()->json([
            'success' => true,
            'message' => 'Catering event converted to order',
            'data' => $order,
        ], 201);
    }

    /**
     * The stored event total.
     *
     * The client may omit `total` (or send null) and let the server derive it.
     * Order of precedence:
     *   1. An explicit non-empty `total` from the request (authoritative).
     *   2. The menu line items: sum of unit_price × quantity (selling_price
     *      fallback when a line omits unit_price, matching the sale conversion).
     *   3. The pricing model (per-head × pax, or flat package) + extras − discount.
     * Without this, Eloquent would insert NULL into a NOT NULL column.
     */
    private function resolveTotal(array $data): float
    {
        if (array_key_exists('total', $data) && $data['total'] !== null && $data['total'] !== '') {
            return (float) $data['total'];
        }

        $menu = $data['menu'] ?? [];
        if (! empty($menu)) {
            $ids = array_values(array_filter(array_map(
                fn ($i) => $i['product_id'] ?? null, $menu
            )));
            $prices = \App\Models\Product::whereIn('id', $ids)->pluck('selling_price', 'id');

            $menuTotal = 0.0;
            foreach ($menu as $item) {
                $unit = isset($item['unit_price']) && $item['unit_price'] !== null
                    ? (float) $item['unit_price']
                    : (float) ($prices[$item['product_id']] ?? 0);
                $menuTotal += $unit * (int) ($item['quantity'] ?? 0);
            }

            if ($menuTotal > 0) {
                return round($menuTotal, 2);
            }
        }

        return (new CateringEvent($data))->computedTotal();
    }

    private function validateEvent(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:200',
            'client_name' => 'required|string|max:150',
            'client_phone' => 'nullable|string|max:40',
            'event_date' => 'required|date',
            'venue' => 'nullable|string|max:200',
            'guests' => 'nullable|integer|min:0',
            'menu' => 'nullable|array',
            'menu.*.product_id' => 'required|exists:products,id',
            'menu.*.quantity' => 'required|integer|min:1',
            'menu.*.unit_price' => 'nullable|numeric|min:0',
            'total' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'status' => 'nullable|in:inquiry,booked,confirmed,completed,cancelled',
        ]);
    }

    /**
     * Guard: every product in an event menu must belong to the active business.
     */
    private function assertMenuProductsActive(array $menu): void
    {
        foreach ($menu as $item) {
            if (! empty($item['product_id'])) {
                $this->assertProductIdInActiveBusiness((int) $item['product_id']);
            }
        }
    }

    private function present(CateringEvent $e): array
    {
        return [
            'id' => $e->id,
            'title' => $e->title,
            'client_name' => $e->client_name,
            'client_phone' => $e->client_phone,
            'event_date' => $e->event_date?->toDateString(),
            'venue' => $e->venue,
            'guests' => $e->guests,
            'menu' => $e->menu,
            'total' => $e->total,
            'advance_paid' => $e->advance_paid,
            'balance' => round((float) $e->total - (float) $e->advance_paid, 2),
            'status' => $e->status,
            'created_at' => $e->created_at,
            'updated_at' => $e->updated_at,
        ];
    }
}
