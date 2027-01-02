<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\HeldOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Services\SaleLineService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class HeldOrderController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    /**
     * Held orders (not yet converted), newest first, with cashier + customer.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = HeldOrder::with('user:id,name', 'customer:id,name')
            ->where('status', 'held')
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('held_orders', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->latest('held_at')
            ->paginate($per)
            ->withQueryString();

        $items = collect($paginator->items())->map(fn (HeldOrder $h) => $this->present($h));

        return response()->json([
            'success' => true,
            'message' => 'Held orders retrieved',
            'data' => [
                'items' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(HeldOrder $heldOrder)
    {
        $this->assertInActiveBusiness($heldOrder);

        return response()->json([
            'success' => true,
            'message' => 'Held order retrieved',
            'data' => $this->present($heldOrder->load('user:id,name', 'customer:id,name')),
        ]);
    }

    /**
     * Hold an active cart. Totals are recomputed server-side from product prices.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight_unit' => 'nullable|string|max:16',
            'items.*.fixed_price' => 'nullable|numeric|min:0',
            'items.*.product_unit_id' => 'nullable|integer|exists:product_units,id',
            // Restaurant: menu modifiers chosen on a held line (add-ons).
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|gt:0',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        try {
            [$subtotal, $discount, $tax, $total, $items] = $this->compute($data['items'], $data['discount'] ?? 0);

            $held = HeldOrder::create([
                'user_id' => $request->user()->id,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'items' => $items,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
                'status' => 'held',
                'held_at' => now(),
                ...(\Illuminate\Support\Facades\Schema::hasColumn('held_orders', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Order held',
            'data' => $this->present($held->load('user:id,name', 'customer:id,name')),
        ], 201);
    }

    public function update(Request $request, HeldOrder $heldOrder)
    {
        $this->assertInActiveBusiness($heldOrder);

        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight_unit' => 'nullable|string|max:16',
            'items.*.fixed_price' => 'nullable|numeric|min:0',
            'items.*.product_unit_id' => 'nullable|integer|exists:product_units,id',
            // Restaurant: menu modifiers chosen on a held line (add-ons).
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|gt:0',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        try {
            [$subtotal, $discount, $tax, $total, $items] = $this->compute($data['items'], $data['discount'] ?? 0);

            $heldOrder->update([
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'items' => $items,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Held order updated',
            'data' => $this->present($heldOrder->fresh('user:id,name', 'customer:id,name')),
        ]);
    }

    public function destroy(HeldOrder $heldOrder)
    {
        $this->assertInActiveBusiness($heldOrder);

        $heldOrder->delete();

        return response()->json([
            'success' => true,
            'message' => 'Held order removed',
        ]);
    }

    /**
     * Bulk held-order actions (admin), scoped to the active business type.
     * Held orders are not financial history — they are uncompleted carts, so
     * deleting them is safe. Supported: delete.
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, HeldOrder::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
        ], 'held orders');
    }

    /**
     * Recompute totals from product prices and normalize line items.
     *
     * @return array{0:float,1:float,2:float,3:float,4:array}
     */
    private function compute(array $lines, float $discountInput): array
    {
        $products = Product::whereIn('id', collect($lines)->pluck('product_id'))
            ->get()
            ->keyBy('id');

        $items = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $product = $products->get($line['product_id']);
            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages([
                    'items' => 'A selected product is no longer available.',
                ]);
            }
            // Ownership: a held order can only reference the active business's products.
            // Untagged (legacy) products are treated as belonging.
            if (! $this->belongsToActiveBusiness($product->business_type)) {
                throw ValidationException::withMessages([
                    'items' => "Product \"{$product->name}\" belongs to another business type.",
                ]);
            }
            // Resolve the line the same way the order flow does: weighable
            // (weight / weight_unit / fixed_price) and multi-unit lines convert
            // to the product's base unit and keep fractional quantities.
            $pricing = app(SaleLineService::class)->linePricing($line, $product);
            $qty = round((float) $pricing['quantity'], 3);

            // Resolve menu modifiers (restaurant add-ons) authoritatively — the
            // same rules the order path uses (required-group and selection caps).
            // The extra price is added to the held line total and the selection
            // snapshot is persisted so a resumed cart restores the same options.
            $resolved = app(SaleLineService::class)->resolveLineModifiers($line, $product);
            $extra = collect($resolved)->sum('extra_price');
            $lineTotal = round($pricing['line_total'] + $extra, 2);

            $subtotal += $lineTotal;
            $items[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'quantity' => $qty,
                'unit_price' => $pricing['unit_price'],
                'line_total' => $lineTotal,
                'modifiers' => $resolved,
                ...($pricing['weight_kg'] !== null ? ['weight_kg' => $pricing['weight_kg']] : []),
                ...($pricing['weight_value'] !== null ? ['weight_value' => $pricing['weight_value'], 'weight_unit' => $pricing['weight_unit']] : []),
                ...($pricing['product_unit_id'] !== null ? ['product_unit_id' => $pricing['product_unit_id'], 'unit_quantity' => $pricing['unit_quantity']] : []),
            ];
        }

        $discount = round((float) $discountInput, 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages([
                'discount' => 'Discount cannot exceed the subtotal.',
            ]);
        }

        $taxable = round($subtotal - $discount, 2);
        $tax = round($taxable * Setting::taxRate(), 2);
        $total = round($taxable + $tax, 2);

        return [round($subtotal, 2), $discount, $tax, $total, $items];
    }

    private function present(HeldOrder $h): array
    {
        return [
            'id' => $h->id,
            'cashier' => $h->user?->name,
            'customer_id' => $h->customer_id,
            'customer' => $h->customer?->name ?? $h->customer_name,
            'items' => $h->items,
            'items_count' => collect($h->items)->sum('quantity'),
            'subtotal' => $h->subtotal,
            'discount_amount' => $h->discount_amount,
            'tax' => $h->tax,
            'total' => $h->total,
            'notes' => $h->notes,
            'status' => $h->status,
            'held_at' => $h->held_at,
        ];
    }
}
