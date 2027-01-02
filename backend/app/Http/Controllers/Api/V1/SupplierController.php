<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Supplier;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    use GuardsBusinessType;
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
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'license_number' => 'nullable|string|max:80',
            'license_expiry' => 'nullable|date',
        ]);

        // A supplier created in the active business belongs to it (pharmacy
        // suppliers carry a drug licence that is verified separately).
        $data['business_type'] = \App\Models\Setting::activeBusinessType();

        $supplier = Supplier::create($data);

        return response()->json(['success' => true, 'message' => 'Supplier created', 'data' => $supplier], 201);
    }

    public function show(Supplier $supplier)
    {
        $this->assertInActiveBusiness($supplier);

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
        $this->assertInActiveBusiness($supplier);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:suppliers,phone,'.$supplier->id,
            'email' => 'nullable|email|max:255|unique:suppliers,email,'.$supplier->id,
            'address' => 'nullable|string|max:500',
            'group_id' => 'nullable|integer|exists:supplier_groups,id',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'license_number' => 'nullable|string|max:80',
            'license_expiry' => 'nullable|date',
        ]);

        $supplier->update($data);

        return response()->json(['success' => true, 'message' => 'Supplier updated', 'data' => $supplier->fresh()]);
    }

    /**
     * Verify (or reject / reset) a supplier's drug licence. Records who
     * verified it and when; the supplier is "verified" only while the licence
     * has not expired (see Supplier::isVerified()).
     */
    public function verify(Request $request, Supplier $supplier)
    {
        // Ownership: a supplier explicitly tagged with another business type can
        // never be verified/rejected from the active vertical (the same rule the
        // product/customer guards apply). Untagged (legacy) suppliers belong.
        $supplierType = $supplier->business_type;
        if ($supplierType !== null && $supplierType !== \App\Models\Setting::activeBusinessType()) {
            abort(403, 'This supplier belongs to another business type.');
        }

        $data = $request->validate([
            'verification_status' => 'required|in:verified,rejected,unverified',
            'license_number' => 'nullable|string|max:80',
            'license_expiry' => 'nullable|date',
            'verification_notes' => 'nullable|string|max:2000',
        ]);

        $updates = [
            'verification_status' => $data['verification_status'],
            'verification_notes' => $data['verification_notes'] ?? $supplier->verification_notes,
        ];

        if (! empty($data['license_number'])) {
            $updates['license_number'] = $data['license_number'];
        }
        if (! empty($data['license_expiry'])) {
            $updates['license_expiry'] = $data['license_expiry'];
        }

        if ($data['verification_status'] === 'unverified') {
            $updates['verified_at'] = null;
            $updates['verified_by'] = null;
        } else {
            $updates['verified_at'] = now();
            $updates['verified_by'] = $request->user()->id;
        }

        $supplier->update($updates);

        return response()->json([
            'success' => true,
            'message' => $data['verification_status'] === 'verified'
                ? 'Supplier verified'
                : ($data['verification_status'] === 'rejected' ? 'Supplier rejected' : 'Supplier verification reset'),
            'data' => $supplier->fresh(),
        ]);
    }

    public function destroy(Supplier $supplier)
    {
        $this->assertInActiveBusiness($supplier);

        // Purchases and supplier payment batch items reference suppliers with
        // ON DELETE RESTRICT. Refuse cleanly (409) instead of letting the
        // foreign-key constraint abort the request with a 500.
        $hasRestrictedHistory = $supplier->purchases()->exists()
            || \Illuminate\Support\Facades\DB::table('supplier_payment_batch_items')
                ->where('supplier_id', $supplier->id)->exists();

        if ($hasRestrictedHistory) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a supplier that has purchases or payment records. Deactivate it instead.',
            ], 409);
        }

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
            'edit' => fn (Collection $rows) => $this->bulkEditSuppliers($request, $rows),
        ], 'suppliers');
    }

    /**
     * Bulk-edit supplier segmentation fields. Only fields explicitly selected
     * are written; everything else on the supplier is preserved.
     */
    private function bulkEditSuppliers(Request $request, Collection $rows): array
    {
        return $this->bulkEditAction($request, $rows, [
            'group_id' => ['type' => 'fk', 'model' => \App\Models\SupplierGroup::class, 'scope' => null],
            'is_active' => ['type' => 'bool'],
        ]);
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
