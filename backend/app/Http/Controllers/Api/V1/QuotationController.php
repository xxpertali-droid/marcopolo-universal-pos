<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Setting;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QuotationController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $query = Quotation::with('user:id,name', 'customer:id,name')
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('quotations', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Quotations retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn (Quotation $q) => $this->present($q)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(Quotation $quotation)
    {
        $this->assertInActiveBusiness($quotation);

        return response()->json([
            'success' => true,
            'message' => 'Quotation retrieved',
            'data' => $this->present($quotation->load('user:id,name', 'customer:id,name')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'discount' => 'nullable|numeric|min:0',
            'valid_until' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        try {
            [$subtotal, $discount, $tax, $total, $items] = $this->compute($data['items'], $data['discount'] ?? 0);
            $quotation = Quotation::create([
                'quotation_number' => $this->nextNumber(),
                'user_id' => $request->user()->id,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'items' => $items,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'status' => 'draft',
                'valid_until' => $data['valid_until'] ?? null,
                'notes' => $data['notes'] ?? null,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('quotations', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation created',
            'data' => $this->present($quotation->load('user:id,name', 'customer:id,name')),
        ], 201);
    }

    public function update(Request $request, Quotation $quotation)
    {
        $this->assertInActiveBusiness($quotation);

        if ($quotation->status === 'converted') {
            return response()->json(['success' => false, 'message' => 'Converted quotations cannot be edited.'], 422);
        }

        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'discount' => 'nullable|numeric|min:0',
            'valid_until' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        try {
            [$subtotal, $discount, $tax, $total, $items] = $this->compute($data['items'], $data['discount'] ?? 0);
            $quotation->update([
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'items' => $items,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'valid_until' => $data['valid_until'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation updated',
            'data' => $this->present($quotation->fresh('user:id,name', 'customer:id,name')),
        ]);
    }

    public function destroy(Quotation $quotation)
    {
        $this->assertInActiveBusiness($quotation);

        if ($quotation->status === 'converted') {
            return response()->json(['success' => false, 'message' => 'Converted quotations cannot be deleted.'], 422);
        }
        $quotation->delete();

        return response()->json(['success' => true, 'message' => 'Quotation deleted']);
    }

    /**
     * Bulk quotation actions (admin), scoped to the active business type.
     * Supported: delete (converted quotations are skipped), set-status, edit
     * (valid_until / notes).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Quotation::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status === 'converted') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'set-status' => function (Collection $rows) use ($request) {
                $data = $request->validate([
                    'status' => ['required', Rule::in(['draft', 'sent', 'accepted', 'declined', 'expired'])],
                ]);
                $updated = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status === 'converted') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->update(['status' => $data['status']]);
                    $updated++;
                }

                return ['processed' => $updated, 'skipped' => $skipped];
            },
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'valid_until' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
            ]),
        ], 'quotations');
    }

    /**
     * Update a quotation's lifecycle status (sent/accepted/declined/expired).
     */
    public function status(Request $request, Quotation $quotation)
    {
        $this->assertInActiveBusiness($quotation);

        $data = $request->validate([
            'status' => ['required', Rule::in(['sent', 'accepted', 'declined', 'expired', 'draft'])],
        ]);

        if ($quotation->status === 'converted') {
            return response()->json(['success' => false, 'message' => 'Converted quotations cannot change status.'], 422);
        }

        $quotation->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Quotation marked '.$data['status'],
            'data' => $this->present($quotation->fresh('user:id,name', 'customer:id,name')),
        ]);
    }

    /**
     * Convert an accepted quotation into a real POS order (stock deducted, sale recorded).
     */
    public function convert(Request $request, Quotation $quotation)
    {
        $this->assertInActiveBusiness($quotation);

        if ($quotation->status === 'converted') {
            return response()->json(['success' => false, 'message' => 'This quotation was already converted.'], 422);
        }

        $data = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'card', 'mobile', 'credit', 'partial'])],
            'paid_amount' => 'nullable|numeric|min:0',
        ]);

        try {
            // Concurrency-safe invoice number (row-locked sequence) + bounded
            // retry on collision — see InvoiceNumberService.
            $order = app(\App\Services\InvoiceNumberService::class)->withRetry(
                function (callable $allocateNumber) use ($request, $quotation, $data) {
                    return DB::transaction(function () use ($request, $quotation, $data, $allocateNumber) {
                $orderNumber = $allocateNumber(); // allocated inside the transaction (no burn on rollback)
                $lines = collect($quotation->items);
                $branchId = $request->user()->branch_id;
                $products = Product::whereIn('id', $lines->pluck('product_id'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    if (! $product || ! $product->is_active) {
                        throw ValidationException::withMessages(['items' => 'A quoted product is no longer available.']);
                    }
                    // Ownership: a quotation can only reference the active business's products.
                    // Untagged (legacy) products are treated as belonging.
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }
                    // Branch-aware availability so a quotation conversion cannot
                    // oversell the cashier's branch allocation (matches sales).
                    $available = $product->availableAt($branchId);
                    if ($available < $line['quantity']) {
                        throw ValidationException::withMessages([
                            'items' => "Insufficient stock for \"{$product->name}\" (only {$available} left).",
                        ]);
                    }
                }

                $subtotal = (float) $quotation->subtotal;
                $discount = (float) $quotation->discount_amount;
                $total = (float) $quotation->total;
                $tax = (float) $quotation->tax;

                $method = $data['payment_method'];
                $paidAmount = $total;
                $creditAmount = 0;
                if ($method === 'credit') {
                    $paidAmount = 0;
                    $creditAmount = $total;
                } elseif ($method === 'partial') {
                    $paidAmount = (float) $request->input('paid_amount', 0);
                    $creditAmount = round($total - $paidAmount, 2);
                    if ($paidAmount <= 0 || $paidAmount >= $total) {
                        throw ValidationException::withMessages(['paid_amount' => 'Partial payment must be between 0 and the total.']);
                    }
                }

                if ($creditAmount > 0 && ! $quotation->customer_id) {
                    throw ValidationException::withMessages(['customer_id' => 'A customer is required for credit or partial payment.']);
                }

                $register = CashRegister::where('user_id', $request->user()->id)
                    ->where('status', 'open')
                    ->latest('id')
                    ->first();

                $order = PosOrder::create([
                    'order_number' => $orderNumber,
                    'user_id' => $request->user()->id,
                    'customer_id' => $quotation->customer_id,
                    'cash_register_id' => $register?->id,
                    'branch_id' => $branchId,
                    ...(\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'discount_amount' => $discount,
                    'total' => $total,
                    'paid_amount' => $paidAmount,
                    'credit_amount' => $creditAmount,
                    'payment_method' => $method,
                    'status' => 'paid',
                ]);

                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    PosOrderItem::create([
                        'pos_order_id' => $order->id,
                        'product_id' => $product->id,
                        'product_name' => $line['name'] ?? $product->name,
                        'unit_price' => $line['unit_price'],
                        'quantity' => $line['quantity'],
                        'line_total' => round($line['unit_price'] * $line['quantity'], 2),
                    ]);
                    $product->tracksStock()
                        ? $product->adjustStock(-$line['quantity'], 'sale', 'Quotation '.$quotation->quotation_number, $request->user()->id, $branchId)
                        : null;
                }

                if ($creditAmount > 0 && $quotation->customer_id) {
                    $customer = Customer::find($quotation->customer_id);
                    $customer->charge($creditAmount, $order->order_number, 'Quotation credit '.$quotation->quotation_number, $request->user()->id);
                }

                $this->postSaleToLedger($order, $method, $total, $paidAmount, $creditAmount, $request->user());

                $quotation->update(['status' => 'converted']);

                return $order;
                    });
                }
            );
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation converted to '.$order->order_number,
            'data' => $order->load('items'),
        ], 201);
    }

    /**
     * Post a converted quotation sale to the double-entry ledger (balanced).
     */
    private function postSaleToLedger($order, string $method, float $total, float $paidAmount, float $creditAmount, $user): void
    {
        $date = now()->toDateString();
        $desc = 'Sale '.$order->order_number;

        if ($method === 'cash') {
            AccountService::post('CASH', 'debit', $total, $date, $desc, $order->order_number, $user->id);
        } elseif (in_array($method, ['card', 'mobile'], true)) {
            AccountService::post('BANK', 'debit', $total, $date, $desc, $order->order_number, $user->id);
        } else {
            if ($paidAmount > 0) {
                AccountService::post('CASH', 'debit', $paidAmount, $date, $desc, $order->order_number, $user->id);
            }
            if ($creditAmount > 0) {
                AccountService::post('AR', 'debit', $creditAmount, $date, $desc, $order->order_number, $user->id);
            }
        }

        AccountService::post('SALES', 'credit', $total, $date, $desc, $order->order_number, $user->id);
    }

    private function compute(array $lines, float $discountInput): array
    {
        $items = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $qty = (int) $line['quantity'];
            $price = (float) $line['unit_price'];
            $subtotal += $price * $qty;
            $items[] = [
                'product_id' => (int) $line['product_id'],
                'name' => $line['name'] ?? null,
                'sku' => $line['sku'] ?? null,
                'quantity' => $qty,
                'unit_price' => round($price, 2),
                'line_total' => round($price * $qty, 2),
            ];
        }

        $discount = round((float) $discountInput, 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the subtotal.']);
        }

        $taxable = round($subtotal - $discount, 2);
        $tax = round($taxable * Setting::taxRate(), 2);
        $total = round($taxable + $tax, 2);

        return [round($subtotal, 2), $discount, $tax, $total, $items];
    }

    private function nextNumber(): string
    {
        $last = Quotation::latest('id')->first();
        $n = $last ? ((int) substr($last->quotation_number, 3)) + 1 : 1001;

        return 'QT-'.$n;
    }

    private function present(Quotation $q): array
    {
        return [
            'id' => $q->id,
            'quotation_number' => $q->quotation_number,
            'created_by' => $q->user?->name,
            'customer_id' => $q->customer_id,
            'customer' => $q->customer?->name ?? $q->customer_name,
            'items' => $q->items,
            'items_count' => collect($q->items)->sum('quantity'),
            'subtotal' => $q->subtotal,
            'discount_amount' => $q->discount_amount,
            'tax' => $q->tax,
            'total' => $q->total,
            'status' => $q->status,
            'valid_until' => $q->valid_until,
            'notes' => $q->notes,
            'created_at' => $q->created_at,
        ];
    }
}
