<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPaymentBatch;
use App\Services\AuditService;
use App\Services\SupplierBulkPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class SupplierBulkPaymentController extends Controller
{
    public function __construct(
        private readonly SupplierBulkPaymentService $service,
        private readonly AuditService $audit,
    ) {}

    /**
     * Supplier payables feed for the bulk-payment UI (Grouped Suppliers +
     * Individual Records views). Grouped uses the supplier group id (never the
     * name) so two groups sharing a name stay distinct.
     */
    public function index(Request $request)
    {
        $q = $request->string('q');

        $suppliers = Supplier::with('group:id,name')
            ->inActiveBusiness()
            ->where('payable', '>', 0)
            ->when($q->isNotEmpty(), fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'like', "%{$q}%")
                ->orWhere('phone', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")))
            ->orderBy('name')
            ->get();

        $grouped = $suppliers
            ->groupBy(fn ($s) => $s->group_id ? 'g'.$s->group_id : 'ungrouped')
            ->map(fn ($rows, $key) => [
                'key' => $key,
                'group_id' => $key === 'ungrouped' ? null : (int) substr($key, 1),
                'name' => $key === 'ungrouped' ? 'Ungrouped' : ($rows->first()->group?->name ?? 'Ungrouped'),
                'suppliers' => $rows->map(fn ($s) => $this->present($s))->values(),
                'total' => round($rows->sum('payable'), 2),
                'count' => $rows->count(),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Supplier payables retrieved',
            'data' => [
                'suppliers' => $suppliers->map(fn ($s) => $this->present($s))->values(),
                'groups' => $grouped,
                'total' => round($suppliers->sum('payable'), 2),
                'count' => $suppliers->count(),
            ],
        ]);
    }

    /**
     * Process a bulk payment: several suppliers, one atomic batch.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'payments' => 'required|array|min:1|max:200',
            'payments.*.supplier_id' => 'required|integer|exists:suppliers,id',
            'payments.*.amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|in:cash,bank_transfer,jazzcash,easypaisa',
            'account_id' => 'nullable|integer|exists:accounts,id',
            'payment_date' => 'required|date',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'idempotency_key' => 'nullable|string|max:191',
        ]);

        try {
            $batch = $this->service->process(
                $data['payments'],
                $data['payment_method'],
                isset($data['account_id']) ? (int) $data['account_id'] : null,
                Carbon::parse($data['payment_date'])->toDateString(),
                $data['reference_number'] ?? null,
                $data['notes'] ?? null,
                $data['idempotency_key'] ?? null,
                $request->user(),
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        $this->audit->log(
            'supplier.bulk_payment',
            $request->user()->id,
            [
                'batch_id' => $batch->id,
                'batch_reference' => $batch->batch_reference,
                'total' => (float) $batch->total_amount,
                'suppliers' => $batch->supplier_count,
                'method' => $batch->payment_method,
            ],
            'Bulk supplier payment '.$batch->batch_reference,
            SupplierPaymentBatch::class,
            $batch->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Bulk supplier payment recorded',
            'data' => $this->presentBatch($batch),
        ], 201);
    }

    /**
     * Bulk payment history (paginated) with batch summary + item counts.
     */
    public function history(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $rows = SupplierPaymentBatch::with('user:id,name', 'items')
            ->whereHas('items.supplier', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = $request->string('q');
                $q->where(fn ($w) => $w
                    ->where('batch_reference', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%"));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('payment_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('payment_date', '<=', $request->string('to')))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Bulk payment history retrieved',
            'data' => [
                'items' => collect($rows->items())->map(fn ($b) => [
                    'id' => $b->id,
                    'batch_reference' => $b->batch_reference,
                    'payment_date' => $b->payment_date,
                    'payment_method' => $b->payment_method,
                    'total_amount' => $b->total_amount,
                    'status' => $b->status,
                    'supplier_count' => $b->supplier_count,
                    'reference_number' => $b->reference_number,
                    'by' => $b->user?->name,
                    'created_at' => $b->created_at,
                ]),
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ],
            ],
        ]);
    }

    /**
     * Full batch detail: header + per-supplier item rows (receipt-ready).
     */
    public function show(SupplierPaymentBatch $batch)
    {
        $this->assertBatchInActiveBusiness($batch);

        return response()->json([
            'success' => true,
            'message' => 'Bulk payment batch retrieved',
            'data' => $this->presentBatch($batch->load('items.supplier:id,name,phone,payable', 'user:id,name', 'account:id,name,code')),
        ]);
    }

    /**
     * Print-friendly consolidated receipt for a batch (HTML fragment + rows).
     */
    public function receipt(SupplierPaymentBatch $batch)
    {
        $this->assertBatchInActiveBusiness($batch);

        $batch->load('items.supplier:id,name,phone', 'user:id,name', 'account:id,name,code');

        return response()->json([
            'success' => true,
            'message' => 'Bulk payment receipt retrieved',
            'data' => [
                'batch' => [
                    'batch_reference' => $batch->batch_reference,
                    'payment_date' => $batch->payment_date,
                    'payment_method' => $batch->payment_method,
                    'total_amount' => $batch->total_amount,
                    'status' => $batch->status,
                    'reference_number' => $batch->reference_number,
                    'notes' => $batch->notes,
                    'by' => $batch->user?->name,
                    'account' => $batch->account?->name,
                    'created_at' => $batch->created_at,
                ],
                'items' => $batch->items->map(fn ($i) => [
                    'supplier' => $i->supplier?->name,
                    'transaction_reference' => $i->transaction_reference,
                    'outstanding_before' => $i->outstanding_before,
                    'amount_paid' => $i->amount_paid,
                    'remaining_after' => $i->remaining_after,
                    'status' => $i->status,
                ])->values(),
            ],
        ]);
    }

    /**
     * A batch belongs to the active business when every supplier it pays is
     * untagged (legacy, shared) or tagged with the active type. A batch that
     * pays a foreign supplier is out of scope and must not be readable.
     */
    private function assertBatchInActiveBusiness(SupplierPaymentBatch $batch): void
    {
        $foreign = $batch->items()->whereHas('supplier', function ($q) {
            $type = Setting::activeBusinessType();
            $q->whereNotNull('business_type')->where('business_type', '!=', $type);
        })->exists();

        if ($foreign) {
            abort(403, 'This bulk payment batch belongs to another business type.');
        }
    }

    private function present(Supplier $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'phone' => $s->phone,
            'email' => $s->email,
            'payable' => $s->payable,
            'group_id' => $s->group_id,
            'group_name' => $s->group?->name,
        ];
    }

    private function presentBatch(SupplierPaymentBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'batch_reference' => $batch->batch_reference,
            'payment_date' => $batch->payment_date,
            'payment_method' => $batch->payment_method,
            'total_amount' => $batch->total_amount,
            'status' => $batch->status,
            'supplier_count' => $batch->supplier_count,
            'reference_number' => $batch->reference_number,
            'notes' => $batch->notes,
            'by' => $batch->user?->name,
            'account' => $batch->account ? ['id' => $batch->account->id, 'name' => $batch->account->name, 'code' => $batch->account->code] : null,
            'created_at' => $batch->created_at,
            'items' => $batch->items->map(fn ($i) => [
                'id' => $i->id,
                'supplier_id' => $i->supplier_id,
                'supplier_name' => $i->supplier?->name,
                'transaction_reference' => $i->transaction_reference,
                'outstanding_before' => $i->outstanding_before,
                'amount_paid' => $i->amount_paid,
                'remaining_after' => $i->remaining_after,
                'status' => $i->status,
            ])->values(),
        ];
    }
}
