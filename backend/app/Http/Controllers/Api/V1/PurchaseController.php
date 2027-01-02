<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    use HandlesBulkActions;

    /**
     * List purchases (supplier + item count), newest first, paginated.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $paginator = Purchase::with('supplier:id,name')
            ->withCount('items')
            ->whereHas('items.product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('purchase_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('purchase_date', '<=', $request->string('to')))
            ->when($request->filled('q'), fn ($q) => $q->where('reference', 'like', '%'.$request->string('q').'%'))
            ->when($request->boolean('returnable'), fn ($q) => $q->where('status', '!=', 'returned'))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Purchases retrieved',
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

    public function show(Request $request, Purchase $purchase)
    {
        $this->assertPurchaseInActiveBusiness($purchase);

        return response()->json([
            'success' => true,
            'message' => 'Purchase retrieved',
            'data' => $purchase->load('items', 'supplier:id,name', 'user:id,name'),
        ]);
    }

    /**
     * Receive stock: record a purchase, increase product stock, increase supplier payable.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:1000000',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.batch_number' => 'nullable|string|max:64',
            'items.*.unit' => 'nullable|string|max:16',
            'paid_amount' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'expenses' => 'nullable|numeric|min:0',
            'reference' => 'nullable|string|max:100',
            'invoice_number' => 'nullable|string|max:100',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'purchase_date' => 'nullable|date',
            // false = create the PO without receiving stock yet (receive it
            // later via POST /purchases/{purchase}/receive). Default true keeps
            // the historical one-step receive behaviour.
            'receive' => 'nullable|boolean',
        ]);

        $receiveNow = ($data['receive'] ?? null) !== false;

        try {
            $purchase = DB::transaction(function () use ($request, $data, $receiveNow) {
                $lines = collect($data['items']);
                $products = Product::whereIn('id', $lines->pluck('product_id'))->lockForUpdate()->get()->keyBy('id');

                $subtotal = 0;
                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'A selected product no longer exists.']);
                    }
                    // Ownership: a purchase can only receive the active business's
                    // products. Blocks cross-business stock receiving. Untagged
                    // (legacy) products are treated as belonging.
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }
                    $conversion = app(\App\Services\UnitConversionService::class);
                    $purchaseQty = (float) $line['quantity'];
                    $productBaseUnit = $conversion->unitKeyFromProduct($product);
                    if (! empty($line['unit'])) {
                        try {
                            $purchaseQty = $conversion->convert($purchaseQty, $line['unit'], $productBaseUnit);
                        } catch (\InvalidArgumentException $e) {
                            throw ValidationException::withMessages(['items' => "Purchase unit for \"{$product->name}\" is incompatible with its stock unit."]);
                        }
                    }
                    $line['quantity'] = $purchaseQty;
                    $subtotal += $line['unit_cost'] * (float) $line['quantity'];
                }
                $subtotal = round($subtotal, 2);
                $tax = round((float) ($data['tax'] ?? 0), 2);
                $expenses = round((float) ($data['expenses'] ?? 0), 2);
                $total = round($subtotal + $tax + $expenses, 2);
                $paid = round((float) ($data['paid_amount'] ?? $total), 2);
                $credit = round($total - $paid, 2);

                $ref = $data['reference'] ?? 'PUR-'.now()->format('ymdHis').'-'.$data['supplier_id'];
                $date = $data['purchase_date'] ?? now()->toDateString();

                // When the caller does not give an explicit due date, fall back to
                // the supplier's negotiated payment terms: purchase date + N days.
                $dueDate = $data['due_date'] ?? null;
                if ($dueDate === null) {
                    $termsDays = (int) (Supplier::whereKey($data['supplier_id'])->value('payment_terms_days') ?? 0);
                    if ($termsDays > 0) {
                        $dueDate = \Illuminate\Support\Carbon::parse($date)->addDays($termsDays)->toDateString();
                    }
                }

                $purchase = Purchase::create([
                    'supplier_id' => $data['supplier_id'],
                    'user_id' => $request->user()->id,
                    'reference' => $ref,
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'due_date' => $dueDate,
                    'notes' => $data['notes'] ?? null,
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'expenses' => $expenses,
                    'total' => $total,
                    'paid_amount' => $paid,
                    'credit_amount' => max(0, $credit),
                    // Not receiving now ⇒ partial receipt by definition.
                    'status' => ($receiveNow && $credit <= 0) ? 'received' : 'partial',
                    'purchase_date' => $date,
                ]);

                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    $purchaseItem = PurchaseItem::create([
                        'purchase_id' => $purchase->id,
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'quantity' => round((float) $line['quantity'], 3),
                        'received_quantity' => $receiveNow ? round((float) $line['quantity'], 3) : 0,
                        'unit_cost' => $line['unit_cost'],
                        'line_total' => round($line['unit_cost'] * (float) $line['quantity'], 2),
                        'expiry_date' => $line['expiry_date'] ?? null,
                        'batch_number' => $line['batch_number'] ?? null,
                    ]);
                    if ($receiveNow) {
                        $qty = round((float) $line['quantity'], 3);
                        // Weighted-average costing: update the product's moving
                        // average cost from the received quantity and unit cost.
                        if ($product->tracksStock()) {
                            app(\App\Services\WeightedAverageCostService::class)
                                ->applyPurchase($product, $qty, (float) $line['unit_cost']);
                        }
                        $product->adjustStock(
                            $qty,
                            'purchase',
                            'Purchase '.$ref,
                            $request->user()->id,
                            $request->user()->branch_id
                        );

                        // Expiry / batch-tracked grocery purchases create a real
                        // lot so FEFO sales and near-expiry reporting work.
                        if (! empty($line['expiry_date']) || ! empty($line['batch_number']) || $product->batch_tracking || $product->expiry_date) {
                            $batch = $product->batches()->create([
                                'purchase_id' => $purchase->id,
                                'batch_number' => $line['batch_number'] ?? ('PUR-'.$purchase->id),
                                'expiry_date' => $line['expiry_date'] ?? $product->expiry_date,
                                'cost_price' => $line['unit_cost'],
                                'quantity' => $qty,
                                'received_at' => now(),
                            ]);
                            $purchaseItem->update(['product_batch_id' => $batch->id]);
                        }
                    }
                }

                $supplier = Supplier::find($data['supplier_id']);
                $supplier->addPurchase($total, $ref, 'Purchase receiving '.$ref, $request->user()->id);
                if ($paid > 0) {
                    $supplier->paySupplier($paid, 'PAY-'.$ref, 'Payment on purchase '.$ref, $request->user()->id);
                }

                // Double entry: the AP liability is recognized when the purchase
                // is recorded. Inventory is debited only as goods are received
                // (immediately when receive=true; later, per receive(), when the
                // PO is received in parts). This keeps the balances correct in
                // both flows: Inventory = goods on hand, AP = unpaid balance.
                AccountService::post('AP', 'credit', $total, $date, 'Purchase receiving '.$ref, $ref, $request->user()->id);
                if ($receiveNow) {
                    AccountService::post('INVENTORY', 'debit', $total, $date, 'Purchase receiving '.$ref, $ref, $request->user()->id);
                }
                if ($paid > 0) {
                    AccountService::post('AP', 'debit', $paid, $date, 'Payment on purchase '.$ref, $ref, $request->user()->id);
                    AccountService::post('CASH', 'credit', $paid, $date, 'Payment on purchase '.$ref, $ref, $request->user()->id);
                }

                return $purchase;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        if ($receiveNow) {
            \App\Events\PurchaseReceived::dispatch($purchase, $request->user());
        }

        return response()->json([
            'success' => true,
            'message' => $receiveNow ? 'Stock received — purchase recorded' : 'Purchase order created — stock not yet received',
            'data' => $purchase->load('items', 'supplier:id,name'),
        ], 201);
    }

    /**
     * Receive stock against a purchase order incrementally. Each item may be
     * received in full or in part (partial receiving). Updates stock, the
     * received quantity and the accounting (inventory debit + payable credit
     * reduction for the value received). Never receives more than ordered.
     */
    public function receive(Request $request, Purchase $purchase)
    {
        $this->assertPurchaseInActiveBusiness($purchase);

        if ($purchase->status === 'returned') {
            return response()->json(['success' => false, 'message' => 'This purchase was returned and can no longer be received.'], 422);
        }

        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer|exists:purchase_items,id',
            'items.*.quantity' => 'required|numeric|min:0',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.batch_number' => 'nullable|string|max:64',
        ]);

        try {
            $purchase = DB::transaction(function () use ($request, $data, $purchase) {
                $purchase->load('items');
                $items = $purchase->items->keyBy('id');

                $totalReceivedValue = 0;
                foreach ($data['items'] as $line) {
                    $item = $items->get($line['id']);
                    if (! $item || $item->purchase_id !== $purchase->id) {
                        throw ValidationException::withMessages(['items' => 'A received line does not belong to this purchase.']);
                    }
                    $qty = round((float) $line['quantity'], 3);
                    if ($qty <= 0) {
                        continue;
                    }
                    $remaining = round((float) $item->quantity - (float) $item->received_quantity, 3);
                    if ($qty > $remaining + 0.000001) {
                        throw ValidationException::withMessages([
                            'items' => "Item \"{$item->product_name}\" already has {$item->received_quantity} received; only {$remaining} more allowed.",
                        ]);
                    }

                    $product = Product::find($item->product_id);
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'A selected product no longer exists.']);
                    }
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }

                    if ($product->tracksStock()) {
                        app(\App\Services\WeightedAverageCostService::class)
                            ->applyPurchase($product, $qty, (float) $item->unit_cost);
                    }
                    $product->adjustStock($qty, 'purchase', 'Receive '.$purchase->reference, $request->user()->id, $request->user()->branch_id);
                    $item->increment('received_quantity', $qty);

                    // Create a lot when expiry / batch info is supplied (or the
                    // product is batch-managed) so FEFO and expiry reports work.
                    if (! empty($line['expiry_date']) || ! empty($line['batch_number']) || $product->batch_tracking || $product->expiry_date) {
                        $batch = $product->batches()->create([
                            'purchase_id' => $purchase->id,
                            'batch_number' => $line['batch_number'] ?? $item->batch_number ?? ('PUR-'.$purchase->id),
                            'expiry_date' => $line['expiry_date'] ?? $item->expiry_date ?? $product->expiry_date,
                            'cost_price' => $item->unit_cost,
                            'quantity' => $qty,
                            'received_at' => now(),
                        ]);
                        $item->update(['product_batch_id' => $batch->id]);
                    }

                    $value = round($qty * (float) $item->unit_cost, 2);
                    $totalReceivedValue += $value;

                    // Goods arrived: debit inventory. The AP liability was already
                    // recognized at purchase creation (AP credit), so it is not
                    // touched here — Inventory accumulates, AP stays the unpaid
                    // balance. No double-entry imbalance.
                    AccountService::post('INVENTORY', 'debit', $value, now()->toDateString(), 'Receive '.$purchase->reference, $purchase->reference, $request->user()->id);
                }

                if ($totalReceivedValue <= 0) {
                    throw ValidationException::withMessages(['items' => 'Nothing to receive.']);
                }

                // Recompute status: fully received AND fully paid ⇒ received.
                $purchase->refresh();
                $purchase->load('items');
                $fullyReceived = $purchase->isFullyReceived();
                $credit = (float) $purchase->credit_amount;
                $purchase->update(['status' => ($fullyReceived && $credit <= 0) ? 'received' : 'partial']);

                return $purchase->fresh('items', 'supplier:id,name', 'user:id,name');
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        \App\Events\PurchaseReceived::dispatch($purchase, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Stock received against purchase',
            'data' => $purchase,
        ]);
    }

    /**
     * A record belongs to the active business when it is untagged (legacy) or
     * explicitly tagged with the active type. Mirrors GuardsBusinessType.
     */
    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }

    /**
     * A purchase belongs to the active business when at least one of its line
     * items references a product of the active type (or a legacy untagged
     * product). Guards the route-bound show / receive / return actions so a
     * client scoped to one vertical can never receive, return or read another
     * vertical's purchase by guessing an ID.
     */
    private function assertPurchaseInActiveBusiness(Purchase $purchase): void
    {
        $inScope = $purchase->items()->whereHas('product', function ($q) {
            $q->where(Setting::activeBusinessScope());
        })->exists();

        if (! $inScope) {
            abort(403, 'This purchase belongs to another business type.');
        }
    }

    /**
     * Return a purchase: reverse stock and reduce the supplier payable.
     */
    public function return(Request $request, Purchase $purchase)
    {
        $this->assertPurchaseInActiveBusiness($purchase);

        if ($purchase->status === 'returned') {
            return response()->json(['success' => false, 'message' => 'This purchase was already returned.'], 422);
        }

        DB::transaction(function () use ($request, $purchase) {
            $purchase->load('items');
            // Only goods actually received are on hand, so only those can be
            // returned. With partial receiving a PO may be returned after just a
            // fraction arrived: the unreceived remainder is cancelled (it never
            // touched stock or inventory) and only the received quantity / value
            // is reversed — never the full ordered amount.
            $receivedValue = 0;
            foreach ($purchase->items as $item) {
                $received = round((float) $item->received_quantity, 3);
                if ($received <= 0) {
                    continue;
                }
                $product = Product::find($item->product_id);
                if ($product) {
                    $product->adjustStock(
                        - $received,
                        'adjustment',
                        'Purchase return '.$purchase->reference,
                        $request->user()->id,
                        $request->user()->branch_id
                    );

                    // Pull the returned quantity back out of its lot, if tracked.
                    if ($item->product_batch_id) {
                        $batch = \App\Models\ProductBatch::find($item->product_batch_id);
                        if ($batch) {
                            $batch->quantity = round(max(0, (float) $batch->quantity - $received), 3);
                            $batch->save();
                        }
                    }
                }
                $receivedValue += round($received * (float) $item->unit_cost, 2);
            }

            $supplier = Supplier::find($purchase->supplier_id);
            $credit = (float) $purchase->credit_amount;
            if ($supplier && $credit > 0) {
                $supplier->paySupplier(
                    $credit,
                    'RET-'.$purchase->reference,
                    'Purchase return '.$purchase->reference,
                    $request->user()->id
                );
            }

            // Reverse the ledger postings: inventory only for the value actually
            // received, the payable (AP) for the unpaid balance, and refund any
            // cash paid. A never-received PO cancels with no inventory entry.
            $paid = (float) $purchase->paid_amount;
            $ref = 'RET-'.$purchase->reference;
            if ($receivedValue > 0) {
                AccountService::post('INVENTORY', 'credit', $receivedValue, now()->toDateString(), 'Purchase return '.$purchase->reference, $ref, $request->user()->id);
            }
            AccountService::post('AP', 'debit', (float) $purchase->total, now()->toDateString(), 'Purchase return '.$purchase->reference, $ref, $request->user()->id);
            if ($paid > 0) {
                AccountService::post('AP', 'credit', $paid, now()->toDateString(), 'Purchase return '.$purchase->reference, $ref, $request->user()->id);
                AccountService::post('CASH', 'debit', $paid, now()->toDateString(), 'Purchase return '.$purchase->reference, $ref, $request->user()->id);
            }

            $purchase->update(['status' => 'returned']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase returned — stock and payable reversed',
            'data' => $purchase->fresh('items', 'supplier:id,name'),
        ]);
    }

    /**
     * Bulk purchase actions (admin only). Scoped to the active business type by
     * HandlesBulkActions (via the item products).
     *
     * Supported actions (whitelisted):
     *   - delete     remove purchase history rows (history only — does NOT
     *                reverse stock; use return for that)
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Purchase::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    // Only fully-cancelled / draft purchases can be safely removed
                    // without leaving orphaned stock expectations.
                    if (in_array($row->status, ['received', 'partial', 'returned'], true)) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
        ], 'purchases');
    }
}
