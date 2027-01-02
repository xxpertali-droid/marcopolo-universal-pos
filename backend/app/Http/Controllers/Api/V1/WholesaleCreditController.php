<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CreditReminder;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;
use App\Services\AccountService;
use App\Services\Wholesale\WholesaleCreditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Wholesale credit management: credit limits / terms, receivables & payables,
 * credit aging, customer statements with due dates, payment reminders and
 * partial/full customer payments.
 *
 * Every balance change goes through the ledger (charge / receivePayment /
 * creditNote) inside a locked transaction — balances are never overwritten.
 */
class WholesaleCreditController extends Controller
{
    public function __construct(private WholesaleCreditService $credit) {}

    /**
     * Customers with credit configuration (limit, terms, hold, outstanding).
     */
    public function customers(Request $request)
    {
        $rows = Customer::inActiveBusiness()
            ->with('salesman:id,name', 'territory:id,name')
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = $request->string('q');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
            })
            ->orderBy('name')
            ->limit(500)
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'price_level' => $c->price_level,
                'is_distributor' => (bool) $c->is_distributor,
                'salesman' => $c->salesman?->only(['id', 'name']),
                'territory' => $c->territory?->only(['id', 'name']),
                'credit_limit' => $c->effectiveCreditLimit(),
                'credit_due_days' => (int) $c->credit_due_days,
                'credit_hold' => (bool) $c->credit_hold,
                'balance' => round((float) $c->balance, 2),
                'is_over_credit_limit' => $c->isOverCreditLimit(),
            ]);

        return response()->json(['success' => true, 'message' => 'Wholesale customers', 'data' => $rows]);
    }

    /**
     * Customer statement with running ledger, due dates and aging buckets.
     */
    public function statement(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);

        $from = $request->filled('from') ? $request->date('from')->startOfDay() : null;
        $to = $request->filled('to') ? $request->date('to')->endOfDay() : null;

        $entries = $customer->ledgerEntries()->with('user:id,name')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderBy('created_at')
            ->get();

        $aging = $this->credit->ageEntries($customer->ledgerEntries()->get(), $to ?: null);

        return response()->json([
            'success' => true,
            'message' => 'Customer statement retrieved',
            'data' => [
                'customer' => $customer->load('group:id,name', 'salesman:id,name', 'territory:id,name'),
                'credit_limit' => $customer->effectiveCreditLimit(),
                'credit_due_days' => (int) $customer->credit_due_days,
                'credit_hold' => (bool) $customer->credit_hold,
                'is_over_credit_limit' => $customer->isOverCreditLimit(),
                'outstanding' => round((float) $customer->balance, 2),
                'total_sales' => round((float) $entries->where('type', 'sale')->sum('amount'), 2),
                'total_payments' => round((float) $entries->where('type', 'payment')->sum('amount'), 2),
                'total_credit_notes' => round((float) $entries->where('type', 'adjustment')->sum('amount'), 2),
                'aging' => $aging,
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Record a full or partial payment against a customer's outstanding balance.
     */
    public function recordPayment(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:120',
        ]);

        $amount = round((float) $data['amount'], 2);

        try {
            $entry = DB::transaction(function () use ($customer, $amount, $data, $request) {
                $customer = Customer::whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
                $balance = (float) $customer->balance;

                if ($amount > $balance + 0.000001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'amount' => "Payment exceeds the outstanding balance ({$balance}).",
                    ]);
                }

                $ref = $data['reference'] ?? 'PAY-C-'.$customer->id.'-'.now()->format('ymdHis');
                $entry = $customer->receivePayment($amount, $ref, $data['description'] ?? 'Payment received', $request->user()->id);

                AccountService::post('CASH', 'debit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);
                AccountService::post('AR', 'credit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);

                return $entry;
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded',
            'data' => ['entry' => $entry, 'customer' => $customer->fresh()],
        ], 201);
    }

    // ---- Outstanding / aging ----------------------------------------------

    public function customerOutstanding()
    {
        return response()->json([
            'success' => true,
            'message' => 'Customer outstanding',
            'data' => $this->credit->customerOutstanding(),
        ]);
    }

    public function supplierOutstanding()
    {
        return response()->json([
            'success' => true,
            'message' => 'Supplier outstanding',
            'data' => $this->credit->supplierOutstanding(),
        ]);
    }

    /**
     * Credit aging for both receivables (customers) and payables (suppliers),
     * bucketed by due date.
     */
    public function creditAging(Request $request)
    {
        $asOf = $request->filled('as_of') ? \Carbon\Carbon::parse($request->string('as_of'))->startOfDay() : now()->startOfDay();

        $customers = Customer::inActiveBusiness()
            ->with('ledgerEntries')
            ->where('balance', '>', 0)
            ->get()
            ->map(function (Customer $c) use ($asOf) {
                $aging = $this->credit->ageEntries($c->ledgerEntries, $asOf);

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'phone' => $c->phone,
                    'balance' => round((float) $c->balance, 2),
                    'credit_due_days' => (int) $c->credit_due_days,
                    'credit_hold' => (bool) $c->credit_hold,
                    ...$aging,
                ];
            })
            ->filter(fn ($r) => $r['total'] > 0)
            ->values();

        $suppliers = Supplier::inActiveBusiness()
            ->with('ledgerEntries')
            ->where('payable', '>', 0)
            ->get()
            ->map(function (Supplier $s) use ($asOf) {
                $aging = $this->credit->ageEntries($s->ledgerEntries, $asOf);

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'phone' => $s->phone,
                    'payable' => round((float) $s->payable, 2),
                    'payment_terms_days' => (int) $s->payment_terms_days,
                    ...$aging,
                ];
            })
            ->filter(fn ($r) => $r['total'] > 0)
            ->values();

        $sum = fn ($rows, $key) => round((float) $rows->sum($key), 2);

        return response()->json([
            'success' => true,
            'message' => 'Credit aging',
            'data' => [
                'as_of' => $asOf->toDateString(),
                'receivables' => [
                    'rows' => $customers,
                    'totals' => [
                        'total' => $sum($customers, 'total'),
                        'current' => $sum($customers, 'current'),
                        'days_1_30' => $sum($customers, 'days_1_30'),
                        'days_31_60' => $sum($customers, 'days_31_60'),
                        'days_61_90' => $sum($customers, 'days_61_90'),
                        'days_90_plus' => $sum($customers, 'days_90_plus'),
                    ],
                ],
                'payables' => [
                    'rows' => $suppliers,
                    'totals' => [
                        'total' => $sum($suppliers, 'total'),
                        'current' => $sum($suppliers, 'current'),
                        'days_1_30' => $sum($suppliers, 'days_1_30'),
                        'days_31_60' => $sum($suppliers, 'days_31_60'),
                        'days_61_90' => $sum($suppliers, 'days_61_90'),
                        'days_90_plus' => $sum($suppliers, 'days_90_plus'),
                    ],
                ],
            ],
        ]);
    }

    // ---- Payment reminders -------------------------------------------------

    public function reminders(Request $request)
    {
        $rows = CreditReminder::with('customer:id,name,phone')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'message' => 'Credit reminders', 'data' => $rows]);
    }

    public function generateReminders(Request $request)
    {
        $created = $this->credit->generateReminders($request->user()->id);
        $created->each(fn ($r) => $r->loadMissing('customer:id,name,phone'));

        return response()->json([
            'success' => true,
            'message' => $created->count().' reminder(s) ready',
            'data' => $created,
        ], 201);
    }

    public function updateReminder(Request $request, CreditReminder $reminder)
    {
        $this->assertOwns($reminder->business_type);

        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'sent', 'dismissed'])],
        ]);

        $reminder->update([
            'status' => $data['status'],
            'sent_at' => $data['status'] === 'sent' ? now() : $reminder->sent_at,
        ]);

        return response()->json(['success' => true, 'message' => 'Reminder updated', 'data' => $reminder->fresh()]);
    }

    public function sendReminder(Request $request, CreditReminder $reminder)
    {
        if ($reminder->business_type && $reminder->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This reminder belongs to another business type.');
        }

        $result = $this->credit->sendReminder($reminder, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Reminder sent via '.$result['delivered_via'],
            'data' => $result,
        ]);
    }

    private function assertOwns(?string $businessType): void
    {
        if ($businessType && $businessType !== Setting::activeBusinessType()) {
            abort(403, 'This customer belongs to another business type.');
        }
    }
}
