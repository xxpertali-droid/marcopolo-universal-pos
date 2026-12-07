<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 10), 1), 100);

        $query = Supplier::when($request->filled('q'), function ($q) use ($request) {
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
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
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
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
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
     * Supplier account statement: chronological ledger with totals.
     */
    public function statement(Request $request, Supplier $supplier)
    {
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
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:100',
        ]);

        $amount = round((float) $data['amount'], 2);

        $entry = DB::transaction(function () use ($supplier, $amount, $request) {
            $supplier = $supplier->lockForUpdate()->first();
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
            $supplier = $supplier->lockForUpdate()->first();
            $ref = 'PAY-S-'.$supplier->id.'-'.now()->format('ymdHis');

            return $supplier->paySupplier($amount, $ref, $request->input('description', 'Payment to supplier'), $request->user()->id);
        });

        \App\Events\PaymentReceived::dispatch('supplier', $supplier, (float) $amount, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Supplier payment recorded',
            'data' => ['entry' => $entry, 'supplier' => $supplier->fresh()],
        ], 201);
    }
}
