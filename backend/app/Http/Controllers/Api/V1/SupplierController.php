<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Supplier;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    use HandlesBulkActions;
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 10), 1), 100);

        $query = Supplier::inActiveBusiness()->when($request->filled('q'), function ($q) use ($request) {
            $s = $request->string('q');
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")
                ->orWhere('phone', 'like', "%{$s}%")
                ->orWhere('email', 'like', "%{$s}%"));
        })->orderBy('name');

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Suppliers retrieved',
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

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:suppliers,phone',
            'email' => 'nullable|email|max:255|unique:suppliers,email',
            'address' => 'nullable|string|max:500',
            'group_id' => 'nullable|integer|exists:supplier_groups,id',
        ]);

        $supplier = Supplier::create($data);

        return response()->json(['success' => true, 'message' => 'Supplier created', 'data' => $supplier], 201);
    }

    public function show(Supplier $supplier)
    {
        return response()->json([
            'success' => true,
            'message' => 'Supplier retrieved',
            'data' => [
                'supplier' => $supplier,
                'ledger' => $supplier->ledgerEntries()->with('user:id,name')->latest()->limit(50)->get(),
            ],
        ]);
    }

    public function update(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:suppliers,phone,'.$supplier->id,
            'email' => 'nullable|email|max:255|unique:suppliers,email,'.$supplier->id,
            'address' => 'nullable|string|max:500',
            'group_id' => 'nullable|integer|exists:supplier_groups,id',
        ]);

        $supplier->update($data);

        return response()->json(['success' => true, 'message' => 'Supplier updated', 'data' => $supplier->fresh()]);
    }

    public function destroy(Supplier $supplier)
    {
        $supplier->delete();

        return response()->json(['success' => true, 'message' => 'Supplier deleted']);
    }

    /**
     * Bulk supplier actions (admin only). Scoped to the active business type.
     * Supported actions: delete.
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Supplier::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
        ], 'suppliers');
    }

    /**
     * Bulk payment to selected suppliers (reduces each supplier's payable).
     *
     * Modes:
     *   - full    : pay the entire outstanding payable for each selected supplier
     *   - partial : pay a fixed amount per supplier (validated against payable)
     *
     * Each supplier is processed independently inside the shared transaction, so
     * one supplier with a zero balance is skipped rather than failing the batch.
     * The whole batch is scoped to the active business type.
     */
    public function bulkPay(Request $request)
    {
        return $this->bulkFinancialAction(
            $request,
            Supplier::query(),
            [
                'mode' => 'required|in:full,partial',
                'amount' => 'required_if:mode,partial|numeric|min:0.01',
                'description' => 'nullable|string|max:255',
            ],
            function (Supplier $supplier, array $data) use ($request) {
                $payable = (float) $supplier->payable;
                if ($payable <= 0) {
                    return ['status' => 'skipped', 'message' => 'No outstanding payable.'];
                }

                $amount = $data['mode'] === 'full'
                    ? $payable
                    : min((float) $data['amount'], $payable);

                if ($amount <= 0) {
                    return ['status' => 'skipped', 'message' => 'Amount is zero.'];
                }

                $ref = 'PAY-S-'.$supplier->id.'-'.now()->format('ymdHis');
                $supplier->paySupplier($amount, $ref, $data['description'] ?? 'Bulk supplier payment', $request->user()->id);

                // Double entry (mirrors SupplierBulkPaymentService): debit AP, credit
                // cash. Without it the general ledger drifts from payables on every
                // bulk supplier payment.
                AccountService::post('AP', 'debit', $amount, now()->toDateString(), 'Payment to '.$supplier->name, $ref, $request->user()->id);
                AccountService::post('CASH', 'credit', $amount, now()->toDateString(), 'Payment to '.$supplier->name, $ref, $request->user()->id);

                \App\Events\PaymentReceived::dispatch('supplier', $supplier, (float) $amount, $request->user());

                return ['status' => 'paid', 'amount' => $amount];
            },
            'supplier payments'
        );
    }

    /**
     * Supplier account statement: chronological ledger with totals.
     */
    public function statement(Request $request, Supplier $supplier)
    {
        abort_unless(
            \App\Models\Setting::activeBusinessType() === null
                || $supplier->business_type === null
                || $supplier->business_type === \App\Models\Setting::activeBusinessType(),
            403,
            'This supplier belongs to another business type.'
        );

        $from = $request->filled('from') ? $request->date('from')->startOfDay() : null;
        $to = $request->filled('to') ? $request->date('to')->endOfDay() : null;

        $entries = $supplier->ledgerEntries()->with('user:id,name')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderBy('created_at')->get();

        $purchases = number_format(round((float) $entries->where('type', 'purchase')->sum('amount'), 2), 2, '.', '');
        $payments = number_format(round((float) $entries->where('type', 'payment')->sum('amount'), 2), 2, '.', '');

        return response()->json([
            'success' => true,
            'message' => 'Supplier statement retrieved',
            'data' => [
                'supplier' => $supplier->load('group:id,name'),
                'outstanding' => $supplier->payable,
                'total_purchases' => $purchases,
                'total_payments' => $payments,
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Record a purchase from the supplier (increases payable + history).
     */
    public function recordPurchase(Request $request, Supplier $supplier)
    {
        abort_unless(
            \App\Models\Setting::activeBusinessType() === null
                || $supplier->business_type === null
                || $supplier->business_type === \App\Models\Setting::activeBusinessType(),
            403,
            'This supplier belongs to another business type.'
        );

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:100',
        ]);

        $amount = round((float) $data['amount'], 2);

        $entry = DB::transaction(function () use ($supplier, $amount, $request) {
            // Lock the route-bound row by its primary key (see CustomerController).
            $supplier = Supplier::whereKey($supplier->getKey())->lockForUpdate()->firstOrFail();
            $ref = $request->input('reference') ?? 'PUR-S-'.$supplier->id.'-'.now()->format('ymdHis');

            return $supplier->addPurchase($amount, $ref, $request->input('description', 'Purchase from supplier'), $request->user()->id);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase recorded',
            'data' => ['entry' => $entry, 'supplier' => $supplier->fresh()],
        ], 201);
    }

    /**
     * Record a payment made to the supplier (reduces payable).
     */
    public function recordPayment(Request $request, Supplier $supplier)
    {
        abort_unless(
            \App\Models\Setting::activeBusinessType() === null
                || $supplier->business_type === null
                || $supplier->business_type === \App\Models\Setting::activeBusinessType(),
            403,
            'This supplier belongs to another business type.'
        );

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
        ]);

        $amount = round((float) $data['amount'], 2);
        $payable = (float) $supplier->payable;

        if ($amount > $payable) {
            return response()->json([
                'success' => false,
                'message' => "Payment exceeds the outstanding payable ({$payable}).",
            ], 422);
        }

        $entry = DB::transaction(function () use ($supplier, $amount, $request) {
            // Lock the route-bound row by its primary key (see CustomerController).
            $supplier = Supplier::whereKey($supplier->getKey())->lockForUpdate()->firstOrFail();
            $ref = 'PAY-S-'.$supplier->id.'-'.now()->format('ymdHis');

            $entry = $supplier->paySupplier($amount, $ref, $request->input('description', 'Payment to supplier'), $request->user()->id);

            // Double entry: accounts payable (debit) and cash drawer (credit), so
            // the general ledger stays in step with the supplier ledger.
            AccountService::post('AP', 'debit', $amount, now()->toDateString(), 'Payment to '.$supplier->name, $ref, $request->user()->id);
            AccountService::post('CASH', 'credit', $amount, now()->toDateString(), 'Payment to '.$supplier->name, $ref, $request->user()->id);

            return $entry;
        });

        \App\Events\PaymentReceived::dispatch('supplier', $supplier, (float) $amount, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Supplier payment recorded',
            'data' => ['entry' => $entry, 'supplier' => $supplier->fresh()],
        ], 201);
    }
}
