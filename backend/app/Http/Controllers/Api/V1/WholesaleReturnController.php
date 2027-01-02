<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Services\AccountService;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Wholesale returns: customer sales returns (restock + credit note / refund)
 * and supplier returns (stock write-off + debit note against the payable).
 *
 * Both flows go through the ledger helpers and write an auditable entry; a
 * balance is never overwritten without a ledger row.
 */
class WholesaleReturnController extends Controller
{
    // ---- Sales returns -----------------------------------------------------

    public function salesReturns(Request $request)
    {
        $rows = SalesReturn::with('customer:id,name', 'items.product:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'message' => 'Sales returns', 'data' => $rows]);
    }

    public function storeSalesReturn(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
            'sales_order_id' => 'nullable|integer|exists:sales_orders,id',
            'return_date' => 'nullable|date',
            'reason' => 'nullable|string|max:255',
            'refund_method' => ['nullable', Rule::in(['credit_note', 'cash', 'bank'])],
            'restock' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.batch_id' => 'nullable|integer|exists:product_batches,id',
            'items.*.restock' => 'sometimes|boolean',
        ]);

        $customer = Customer::find($data['customer_id']);
        if (! $this->belongsToActiveBusiness($customer->business_type)) {
            throw ValidationException::withMessages(['customer_id' => 'This customer belongs to another business type.']);
        }

        try {
            $return = DB::transaction(function () use ($data, $request, $customer) {
                $returnNumber = $this->nextReturnNumber();
                $orderItems = [];
                if (! empty($data['pos_order_id'])) {
                    $orderItems = PosOrderItem::where('pos_order_id', $data['pos_order_id'])
                        ->get()
                        ->groupBy('product_id');
                }

                $subtotal = 0.0;
                $lines = [];
                foreach ($data['items'] as $line) {
                    $product = Product::find($line['product_id']);
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'A selected product no longer exists.']);
                    }
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }

                    $qty = round((float) $line['quantity'], 3);

                    if (! empty($data['pos_order_id'])) {
                        $sold = (float) ($orderItems->get($product->id)?->sum('quantity') ?? 0);
                        $alreadyReturned = (float) SalesReturnItem::whereIn(
                            'sales_return_id',
                            SalesReturn::where('pos_order_id', $data['pos_order_id'])->pluck('id')
                        )->where('product_id', $product->id)->sum('quantity');

                        if ($qty + $alreadyReturned > $sold + 0.000001) {
                            throw ValidationException::withMessages([
                                'items' => "Cannot return {$qty} of \"{$product->name}\" — only ".max(0, $sold - $alreadyReturned).' sold and not yet returned.',
                            ]);
                        }
                    }

                    $unitPrice = isset($line['unit_price']) && $line['unit_price'] !== null
                        ? round((float) $line['unit_price'], 2)
                        : (float) ($orderItems->get($product->id)?->first()?->unit_price ?? $product->selling_price);

                    $lineTotal = round($unitPrice * $qty, 2);
                    $subtotal += $lineTotal;

                    $lines[] = [
                        'product' => $product,
                        'product_id' => $product->id,
                        'batch_id' => $line['batch_id'] ?? null,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'line_total' => $lineTotal,
                        'restock' => (bool) ($line['restock'] ?? $data['restock'] ?? true),
                    ];
                }
                $subtotal = round($subtotal, 2);
                $total = $subtotal;

                $refundMethod = $data['refund_method'] ?? 'credit_note';

                $return = SalesReturn::create([
                    'return_number' => $returnNumber,
                    'customer_id' => $customer->id,
                    'pos_order_id' => $data['pos_order_id'] ?? null,
                    'sales_order_id' => $data['sales_order_id'] ?? null,
                    'return_date' => $data['return_date'] ?? now()->toDateString(),
                    'reason' => $data['reason'] ?? null,
                    'subtotal' => $subtotal,
                    'total' => $total,
                    'restock' => (bool) ($data['restock'] ?? true),
                    'refund_method' => $refundMethod,
                    'status' => 'completed',
                    'notes' => $data['notes'] ?? null,
                    'business_type' => Setting::activeBusinessType(),
                    'created_by' => $request->user()->id,
                ]);

                foreach ($lines as $line) {
                    SalesReturnItem::create([
                        'sales_return_id' => $return->id,
                        'product_id' => $line['product_id'],
                        'product_batch_id' => $line['batch_id'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'line_total' => $line['line_total'],
                        'restock' => $line['restock'],
                    ]);

                    if ($line['restock']) {
                        $product = $line['product'];
                        if ($product->tracksStock()) {
                            $product->adjustStock($line['quantity'], 'refund', 'Sales return '.$returnNumber, $request->user()->id, $request->user()->branch_id);
                        }
                        if ($line['batch_id']) {
                            $batch = ProductBatch::whereKey($line['batch_id'])->lockForUpdate()->first();
                            if ($batch) {
                                $batch->quantity = round((float) $batch->quantity + $line['quantity'], 3);
                                $batch->save();
                            }
                        }
                    }
                }

                // Financial reversal: credit the customer's account or refund cash/bank.
                if ($total > 0) {
                    if ($refundMethod === 'credit_note') {
                        $customer->creditNote($total, $returnNumber, 'Sales return '.$returnNumber, $request->user()->id);
                        AccountService::post('SALES', 'debit', $total, now()->toDateString(), 'Sales return '.$returnNumber, $returnNumber, $request->user()->id);
                        AccountService::post('AR', 'credit', $total, now()->toDateString(), 'Sales return '.$returnNumber, $returnNumber, $request->user()->id);
                    } else {
                        $account = $refundMethod === 'cash' ? 'CASH' : 'BANK';
                        AccountService::post('SALES', 'debit', $total, now()->toDateString(), 'Sales return '.$returnNumber, $returnNumber, $request->user()->id);
                        AccountService::post($account, 'credit', $total, now()->toDateString(), 'Sales return '.$returnNumber, $returnNumber, $request->user()->id);
                    }
                }

                return $return;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        app(AuditService::class)->log('wholesale.sales_return.created', $request->user()->id, [
            'return_number' => $return->return_number, 'total' => (float) $return->total,
        ], 'Wholesale sales return recorded', SalesReturn::class, $return->id);

        return response()->json([
            'success' => true,
            'message' => 'Sales return recorded',
            'data' => $return->load('customer:id,name', 'items.product:id,name'),
        ], 201);
    }

    public function showSalesReturn(SalesReturn $salesReturn)
    {
        $this->assertOwnsReturn($salesReturn);

        return response()->json([
            'success' => true,
            'message' => 'Sales return retrieved',
            'data' => $salesReturn->load('customer:id,name', 'items.product:id,name', 'items.batch:id,batch_number,expiry_date'),
        ]);
    }

    // ---- Supplier returns --------------------------------------------------

    public function supplierReturns(Request $request)
    {
        $rows = SupplierReturn::with('supplier:id,name', 'items.product:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'message' => 'Supplier returns', 'data' => $rows]);
    }

    public function storeSupplierReturn(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'entry_date' => 'nullable|date',
            'reason' => 'required|string|max:255',
            'credit_note_no' => 'nullable|string|max:64',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.cost_price' => 'nullable|numeric|min:0',
            'items.*.batch_id' => 'nullable|integer|exists:product_batches,id',
            'items.*.reason' => 'nullable|string|max:255',
        ]);

        $supplier = Supplier::find($data['supplier_id']);
        if (! $this->belongsToActiveBusiness($supplier->business_type)) {
            throw ValidationException::withMessages(['supplier_id' => 'This supplier belongs to another business type.']);
        }

        try {
            $return = DB::transaction(function () use ($data, $request, $supplier) {
                $returnNumber = $this->nextSupplierReturnNumber();
                $total = 0.0;
                $lines = [];

                foreach ($data['items'] as $line) {
                    $product = Product::find($line['product_id']);
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'A selected product no longer exists.']);
                    }
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }

                    $qty = round((float) $line['quantity'], 3);
                    $batch = ! empty($line['batch_id']) ? ProductBatch::whereKey($line['batch_id'])->lockForUpdate()->first() : null;

                    if ($batch) {
                        if ((int) $batch->product_id !== (int) $product->id) {
                            throw ValidationException::withMessages(['items' => "Batch does not belong to \"{$product->name}\"."]);
                        }
                        if ((float) $batch->quantity + 0.000001 < $qty) {
                            throw ValidationException::withMessages(['items' => "Batch {$batch->batch_number} has only {$batch->quantity} unit(s)."]);
                        }
                    }

                    if ($product->tracksStock()) {
                        if ((float) $product->stock_quantity + 0.000001 < $qty) {
                            throw ValidationException::withMessages(['items' => "Only {$product->stock_quantity} unit(s) of \"{$product->name}\" on hand."]);
                        }
                        $product->adjustStock(-$qty, 'adjustment', 'Supplier return '.$returnNumber, $request->user()->id, $request->user()->branch_id);
                    }

                    if ($batch) {
                        $batch->quantity = round(max(0, (float) $batch->quantity - $qty), 3);
                        $batch->save();
                    }

                    $costPrice = isset($line['cost_price']) && $line['cost_price'] !== null
                        ? round((float) $line['cost_price'], 2)
                        : (float) ($batch?->cost_price ?? $product->costPrice());
                    $lineTotal = round($costPrice * $qty, 2);
                    $total += $lineTotal;

                    $lines[] = [
                        'product_id' => $product->id,
                        'product_batch_id' => $batch?->id,
                        'quantity' => $qty,
                        'cost_price' => $costPrice,
                        'total' => $lineTotal,
                        'reason' => $line['reason'] ?? $data['reason'],
                    ];
                }

                $total = round($total, 2);

                $return = SupplierReturn::create([
                    'supplier_id' => $supplier->id,
                    'return_number' => $returnNumber,
                    'entry_date' => $data['entry_date'] ?? now()->toDateString(),
                    'reason' => $data['reason'],
                    'total' => $total,
                    'status' => 'credited',
                    'credit_note_no' => $data['credit_note_no'] ?? null,
                    'business_type' => Setting::activeBusinessType(),
                    'created_by' => $request->user()->id,
                ]);

                foreach ($lines as $line) {
                    SupplierReturnItem::create(['supplier_return_id' => $return->id, ...$line]);
                }

                if ($total > 0) {
                    $supplier->debitNote($total, $returnNumber, 'Supplier return '.$returnNumber, $request->user()->id);
                    AccountService::post('AP', 'debit', $total, now()->toDateString(), 'Supplier return '.$returnNumber, $returnNumber, $request->user()->id);
                    AccountService::post('INVENTORY', 'credit', $total, now()->toDateString(), 'Supplier return '.$returnNumber, $returnNumber, $request->user()->id);
                }

                return $return;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Supplier return recorded',
            'data' => $return->load('supplier:id,name', 'items.product:id,name'),
        ], 201);
    }

    public function showSupplierReturn(SupplierReturn $supplierReturn)
    {
        if ($supplierReturn->business_type && $supplierReturn->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This supplier return belongs to another business type.');
        }

        return response()->json([
            'success' => true,
            'message' => 'Supplier return retrieved',
            'data' => $supplierReturn->load('supplier:id,name', 'items.product:id,name', 'items.batch:id,batch_number,expiry_date'),
        ]);
    }

    private function assertOwnsReturn(SalesReturn $return): void
    {
        if ($return->business_type && $return->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This sales return belongs to another business type.');
        }
    }

    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }

    private function nextReturnNumber(): string
    {
        $base = 'SR-'.now()->format('ymd');
        $n = 0;
        while (SalesReturn::where('return_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function nextSupplierReturnNumber(): string
    {
        $base = 'SRE-'.now()->format('ymd');
        $n = 0;
        while (SupplierReturn::where('return_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }
}
