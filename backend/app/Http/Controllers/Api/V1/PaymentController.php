<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    use GuardsBusinessType;

    /**
     * Tender methods available to the POS (cash, card, bank transfer, mobile
     * wallet, credit...). Both roles.
     */
    public function methods()
    {
        return response()->json([
            'success' => true,
            'message' => 'Payment methods retrieved',
            'data' => PaymentMethod::active()->orderBy('is_cash', 'desc')->orderBy('name')->get()->map(fn (PaymentMethod $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'code' => $m->code,
                'is_cash' => $m->is_cash,
                'is_active' => $m->is_active,
            ]),
        ]);
    }

    /**
     * Record one or more tender lines against an existing order (split payment
     * or a later partial settlement). Runs in a transaction; mismatched totals
     * roll the whole request back.
     */
    public function store(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        if (in_array($order->status, ['refunded', 'voided'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot record a payment against a '.$order->status.' order.',
            ], 422);
        }

        $data = $request->validate([
            'payments' => 'required|array|min:1',
            'payments.*.method_code' => 'nullable|string|max:50',
            'payments.*.method_id' => 'nullable|integer|exists:payment_methods,id',
            'payments.*.amount' => 'required|numeric|gt:0',
            'payments.*.change' => 'nullable|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:120',
        ]);

        $register = $order->cash_register_id
            ? $order->cashRegister
            : \App\Models\CashRegister::where('user_id', $request->user()->id)->where('status', 'open')->latest('id')->first();

        try {
            $payments = DB::transaction(function () use ($order, $data, $register, $request) {
                return app(PaymentService::class)->recordForOrder(
                    $order,
                    $data['payments'],
                    $register?->id,
                    $request->user()->id,
                    postLedger: true
                );
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment(s) recorded',
            'data' => $this->presentPayments($payments),
        ], 201);
    }

    /**
     * The tender lines for one order (split payments detail).
     */
    public function forOrder(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        return response()->json([
            'success' => true,
            'message' => 'Order payments retrieved',
            'data' => $this->presentPayments($order->payments()->with('paymentMethod:id,name,code,is_cash')->get()),
        ]);
    }

    /**
     * Combined payment history (customer payments + supplier payments).
     */
    public function index()
    {
        $customerPayments = CustomerLedgerEntry::with('customer:id,name')
            ->where('type', 'payment')
            ->whereHas('customer', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn ($e) => [
                'id' => 'C'.$e->id,
                'party_type' => 'customer',
                'party' => $e->customer?->name ?? 'Deleted customer',
                'amount' => $e->amount,
                'reference' => $e->reference,
                'description' => $e->description,
                'balance_after' => $e->balance_after,
                'created_at' => $e->created_at,
            ]);

        $supplierPayments = SupplierLedgerEntry::with('supplier:id,name')
            ->where('type', 'payment')
            ->whereHas('supplier', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn ($e) => [
                'id' => 'S'.$e->id,
                'party_type' => 'supplier',
                'party' => $e->supplier?->name ?? 'Deleted supplier',
                'amount' => $e->amount,
                'reference' => $e->reference,
                'description' => $e->description,
                'balance_after' => $e->balance_after,
                'created_at' => $e->created_at,
            ]);

        $all = $customerPayments
            ->concat($supplierPayments)
            ->sortByDesc('created_at')
            ->values()
            ->take(60);

        return response()->json([
            'success' => true,
            'message' => 'Payment history retrieved',
            'data' => $all,
        ]);
    }

    /**
     * Customer-wise udhaar (receivables) report.
     */
    public function customerUdhaar()
    {
        $customers = Customer::inActiveBusiness()
            ->withSum('orders', 'total')
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->limit(100)
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'balance' => $c->balance,
                'total_purchases' => (float) ($c->orders_sum_total ?? 0),
                'order_count' => $c->orders()->count(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Customer udhaar report retrieved',
            'data' => $customers,
        ]);
    }

    /**
     * Supplier-wise payables report.
     */
    public function supplierPayables()
    {
        $suppliers = Supplier::inActiveBusiness()
            ->where('payable', '>', 0)
            ->orderByDesc('payable')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Supplier payables report retrieved',
            'data' => $suppliers,
        ]);
    }

    /**
     * Present tender lines for the API (method info + net settlement).
     */
    private function presentPayments($payments): array
    {
        return collect($payments)->map(function (Payment $p) {
            $method = $p->relationLoaded('paymentMethod') ? $p->paymentMethod : $p->paymentMethod;

            return [
                'id' => $p->id,
                'order_id' => $p->pos_order_id,
                'method_id' => $p->payment_method_id,
                'method_code' => $method?->code,
                'method_name' => $method?->name,
                'is_cash' => $method?->is_cash,
                'amount' => $p->amount,
                'change_amount' => $p->change_amount,
                'net_amount' => number_format(round((float) $p->amount - (float) $p->change_amount, 2), 2, '.', ''),
                'status' => $p->status,
                'reference' => $p->reference,
                'paid_at' => $p->paid_at,
            ];
        })->all();
    }
}
