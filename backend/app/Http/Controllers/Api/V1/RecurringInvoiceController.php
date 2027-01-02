<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\RecurringInvoice;
use App\Models\Setting;
use App\Services\RecurringInvoiceService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Recurring invoices for the GENERAL business vertical.
 *
 * A schedule (daily / weekly / monthly / quarterly / yearly) bills a customer
 * automatically. The `recurring:run` scheduler generates a real invoice for
 * every due schedule; an admin can also generate one immediately, or
 * pause / resume / cancel a schedule. Totals are computed server-side.
 */
class RecurringInvoiceController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $query = RecurringInvoice::with('customer:id,name')
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Recurring invoices retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn (RecurringInvoice $r) => $this->present($r)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(RecurringInvoice $recurringInvoice)
    {
        $this->assertOwned($recurringInvoice);

        return response()->json([
            'success' => true,
            'message' => 'Recurring invoice retrieved',
            'data' => $this->present($recurringInvoice->load('customer:id,name')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePayload($request);

        try {
            [$subtotal, $discount, $tax, $total] = $this->totals($data['items'], $data['discount'] ?? 0);
            $startDate = $data['start_date'];
            $recurring = RecurringInvoice::create([
                'invoice_number' => $this->nextNumber(),
                'business_type' => Setting::activeBusinessType(),
                'customer_id' => $data['customer_id'] ?? null,
                'title' => $data['title'],
                'schedule' => $data['schedule'],
                'interval' => $data['interval'] ?? 1,
                'day_of_month' => $data['day_of_month'] ?? null,
                'start_date' => $startDate,
                'next_run_date' => $data['next_run_date'] ?? $startDate,
                'end_date' => $data['end_date'] ?? null,
                'items' => $this->normalizeItems($data['items']),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'payment_method' => $data['payment_method'],
                'status' => 'active',
                'auto_generate' => $data['auto_generate'] ?? true,
                'created_by' => $request->user()->id,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Recurring invoice created',
            'data' => $this->present($recurring->load('customer:id,name')),
        ], 201);
    }

    public function update(Request $request, RecurringInvoice $recurringInvoice)
    {
        $this->assertOwned($recurringInvoice);

        if ($recurringInvoice->status === 'cancelled') {
            return response()->json(['success' => false, 'message' => 'Cancelled schedules cannot be edited.'], 422);
        }

        $data = $this->validatePayload($request);

        try {
            [$subtotal, $discount, $tax, $total] = $this->totals($data['items'], $data['discount'] ?? 0);
            $recurringInvoice->update([
                'customer_id' => $data['customer_id'] ?? $recurringInvoice->customer_id,
                'title' => $data['title'] ?? $recurringInvoice->title,
                'schedule' => $data['schedule'] ?? $recurringInvoice->schedule,
                'interval' => $data['interval'] ?? $recurringInvoice->interval,
                'day_of_month' => $data['day_of_month'] ?? $recurringInvoice->day_of_month,
                'start_date' => $data['start_date'] ?? $recurringInvoice->start_date,
                'next_run_date' => $data['next_run_date'] ?? $recurringInvoice->next_run_date,
                'end_date' => array_key_exists('end_date', $data) ? $data['end_date'] : $recurringInvoice->end_date,
                'items' => $this->normalizeItems($data['items']),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'payment_method' => $data['payment_method'] ?? $recurringInvoice->payment_method,
                'auto_generate' => $data['auto_generate'] ?? $recurringInvoice->auto_generate,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Recurring invoice updated',
            'data' => $this->present($recurringInvoice->fresh('customer:id,name')),
        ]);
    }

    public function destroy(RecurringInvoice $recurringInvoice)
    {
        $this->assertOwned($recurringInvoice);
        $recurringInvoice->delete();

        return response()->json(['success' => true, 'message' => 'Recurring invoice deleted']);
    }

    /**
     * Lifecycle transition: active / paused / cancelled.
     */
    public function status(Request $request, RecurringInvoice $recurringInvoice)
    {
        $this->assertOwned($recurringInvoice);

        $data = $request->validate([
            'status' => ['required', Rule::in(RecurringInvoice::STATUSES)],
        ]);

        $recurringInvoice->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Recurring invoice marked '.$data['status'],
            'data' => $this->present($recurringInvoice->fresh('customer:id,name')),
        ]);
    }

    /**
     * Generate an invoice immediately (and advance the schedule).
     */
    public function generateNow(Request $request, RecurringInvoice $recurringInvoice)
    {
        $this->assertOwned($recurringInvoice);

        if ($recurringInvoice->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Only active schedules can generate invoices.'], 422);
        }

        try {
            $order = app(RecurringInvoiceService::class)->generate($recurringInvoice, [
                'user_id' => $request->user()->id,
                'branch_id' => $request->user()->branch_id,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice '.$order->order_number.' generated',
            'data' => $this->present($recurringInvoice->fresh('customer:id,name')),
        ], 201);
    }

    private function validatePayload(Request $request): array
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'title' => 'required|string|max:200',
            'schedule' => ['required', Rule::in(RecurringInvoice::SCHEDULES)],
            'interval' => 'nullable|integer|min:1|max:120',
            'day_of_month' => 'nullable|integer|min:1|max:31',
            'start_date' => 'required|date',
            'next_run_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.title' => 'nullable|string|max:200',
            'items.*.quantity' => 'required|numeric|min:0.01|max:1000000',
            'items.*.unit_price' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'payment_method' => ['required', Rule::in(['cash', 'card', 'mobile', 'credit'])],
            'auto_generate' => 'nullable|boolean',
        ]);

        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }

    private function normalizeItems(array $items): array
    {
        $normalized = [];
        foreach ($items as $line) {
            $qty = (float) $line['quantity'];
            $price = (float) $line['unit_price'];
            $normalized[] = [
                'product_id' => $line['product_id'] ?? null,
                'title' => $line['title'] ?? null,
                'name' => $line['title'] ?? null,
                'quantity' => $qty,
                'unit_price' => round($price, 2),
                'line_total' => round($price * $qty, 2),
            ];
        }

        return $normalized;
    }

    private function totals(array $items, float $discountInput): array
    {
        $subtotal = 0.0;
        foreach ($items as $line) {
            $subtotal += (float) $line['unit_price'] * (float) $line['quantity'];
        }
        $discount = round((float) $discountInput, 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the subtotal.']);
        }
        $taxable = round($subtotal - $discount, 2);
        $tax = round($taxable * Setting::taxRate(), 2);
        $total = round($taxable + $tax, 2);

        return [round($subtotal, 2), $discount, $tax, $total];
    }

    private function assertOwned(RecurringInvoice $recurringInvoice): void
    {
        $type = $recurringInvoice->business_type;
        if ($type !== null && $type !== Setting::activeBusinessType()) {
            abort(403, 'This recurring invoice belongs to another business type.');
        }
    }

    private function nextNumber(): string
    {
        $last = RecurringInvoice::latest('id')->first();
        $n = $last ? ((int) substr($last->invoice_number, 5)) + 1 : 3001;

        return 'RINV-'.$n;
    }

    private function present(RecurringInvoice $r): array
    {
        return [
            'id' => $r->id,
            'invoice_number' => $r->invoice_number,
            'business_type' => $r->business_type,
            'customer_id' => $r->customer_id,
            'customer' => $r->customer?->name,
            'title' => $r->title,
            'schedule' => $r->schedule,
            'interval' => $r->interval,
            'day_of_month' => $r->day_of_month,
            'start_date' => $r->start_date?->toDateString(),
            'next_run_date' => $r->next_run_date?->toDateString(),
            'end_date' => $r->end_date?->toDateString(),
            'items' => $r->items ?? [],
            'subtotal' => $r->subtotal,
            'discount_amount' => $r->discount_amount,
            'tax' => $r->tax,
            'total' => $r->total,
            'payment_method' => $r->payment_method,
            'status' => $r->status,
            'auto_generate' => (bool) $r->auto_generate,
            'last_generated_at' => $r->last_generated_at,
            'created_at' => $r->created_at,
        ];
    }
}
