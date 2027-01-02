<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Setting;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 10), 1), 100);

        $query = Customer::withSum('orders', 'total')
            ->with('group')
            ->inActiveBusiness()
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = $request->string('q');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%"));
            })
            ->orderBy('name');

        $paginator = $query->paginate($per)->withQueryString();

        $items = collect($paginator->items())->map(fn (Customer $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'email' => $c->email,
            'address' => $c->address,
            'balance' => $c->balance,
            'group_id' => $c->group_id,
            'group' => $c->group?->name,
            'group_discount_percent' => (float) ($c->group?->discount_percent ?? 0),
            'card_number' => $c->card_number,
            'price_level' => $c->price_level,
            'is_distributor' => (bool) $c->is_distributor,
            'distributor_commission_percent' => (float) $c->distributor_commission_percent,
            'salesman_id' => $c->salesman_id,
            'route_id' => $c->route_id,
            'territory_id' => $c->territory_id,
            'credit_due_days' => $c->credit_due_days,
            'credit_hold' => (bool) $c->credit_hold,
            'is_active' => (bool) $c->is_active,
            'credit_limit' => $c->effectiveCreditLimit(),
            'is_over_credit_limit' => $c->isOverCreditLimit(),
            'loyalty_points' => $c->loyalty_points,
            'total_purchases' => (float) ($c->orders_sum_total ?? 0),
            'created_at' => $c->created_at,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Customers retrieved',
            'data' => ['items' => $items, 'meta' => $this->meta($paginator)],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:customers,phone',
            'email' => 'nullable|email|max:255|unique:customers,email',
            'address' => 'nullable|string|max:500',
            'group_id' => 'nullable|integer|exists:customer_groups,id',
            'card_number' => 'nullable|string|max:40|unique:customers,card_number',
            'price_level' => 'nullable|in:retail,wholesale,dealer',
            'is_distributor' => 'sometimes|boolean',
            'distributor_commission_percent' => 'nullable|numeric|min:0|max:100',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'route_id' => 'nullable|integer|exists:routes,id',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'credit_due_days' => 'nullable|integer|min:0|max:365',
            'credit_hold' => 'sometimes|boolean',
            'credit_limit' => 'nullable|numeric|min:0',
        ]);

        $customer = Customer::create([
            ...$data,
            // Ownership: a customer created under this business is tagged with
            // the active business type so another vertical can never reference
            // it. (A customer with no orders is otherwise adoptable by any scope.)
            'business_type' => Setting::activeBusinessType(),
        ]);

        return response()->json(['success' => true, 'message' => 'Customer created', 'data' => $customer], 201);
    }

    public function show(Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        return response()->json([
            'success' => true,
            'message' => 'Customer retrieved',
            'data' => [
                'customer' => $customer,
                'total_purchases' => (float) $customer->orders()->sum('total'),
                'order_count' => $customer->orders()->count(),
                'recent_orders' => $customer->orders()->withCount('items')->latest()->limit(5)->get(),
            ],
        ]);
    }

    public function update(Request $request, Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:customers,phone,'.$customer->id,
            'email' => 'nullable|email|max:255|unique:customers,email,'.$customer->id,
            'address' => 'nullable|string|max:500',
            'group_id' => 'nullable|integer|exists:customer_groups,id',
            'card_number' => 'nullable|string|max:40|unique:customers,card_number,'.$customer->id,
            'price_level' => 'nullable|in:retail,wholesale,dealer',
            'is_distributor' => 'sometimes|boolean',
            'distributor_commission_percent' => 'nullable|numeric|min:0|max:100',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'route_id' => 'nullable|integer|exists:routes,id',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'credit_due_days' => 'nullable|integer|min:0|max:365',
            'credit_hold' => 'sometimes|boolean',
            'credit_limit' => 'nullable|numeric|min:0',
            'loyalty_points' => 'nullable|integer|min:0',
        ]);

        $customer->update($data);

        return response()->json(['success' => true, 'message' => 'Customer updated', 'data' => $customer->fresh()]);
    }

    public function destroy(Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $customer->delete();

        return response()->json(['success' => true, 'message' => 'Customer deleted']);
    }

    /**
     * Bulk customer actions (admin only). Scoped to the active business type so
     * selected customers from another vertical can never be processed together.
     *
     * Supported actions (whitelisted):
     *   - delete     hard delete (customers carry their own ledger; no soft deletes)
     *   - activate   is_active = true (customers have no is_active column; kept
     *                for API symmetry but not offered in the UI)
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Customer::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditCustomers($request, $rows),
        ], 'customers');
    }

    /**
     * Bulk-edit customer segmentation / credit fields. Only the fields the user
     * explicitly selected are written; everything else on the customer is kept.
     */
    private function bulkEditCustomers(Request $request, Collection $rows): array
    {
        return $this->bulkEditAction($request, $rows, [
            'group_id' => ['type' => 'fk', 'model' => \App\Models\CustomerGroup::class, 'scope' => null],
            'price_level' => ['type' => 'string'],
            'credit_limit' => ['type' => 'number'],
            'credit_due_days' => ['type' => 'number'],
            'is_active' => ['type' => 'bool'],
        ]);
    }

    /**
     * Bulk payment collection from selected customers (reduces each balance).
     *
     * Modes:
     *   - full    : collect the entire outstanding balance for each customer
     *   - partial : collect a fixed amount per customer (validated against balance)
     *
     * Each customer is processed independently inside the shared transaction, so
     * one customer with a zero balance is skipped rather than failing the batch.
     * The whole batch is scoped to the active business type.
     */
    public function bulkCollect(Request $request)
    {
        return $this->bulkFinancialAction(
            $request,
            Customer::query(),
            [
                'mode' => 'required|in:full,partial',
                'amount' => 'required_if:mode,partial|numeric|min:0.01',
                'description' => 'nullable|string|max:255',
            ],
            function (Customer $customer, array $data) use ($request) {
                $balance = (float) $customer->balance;
                if ($balance <= 0) {
                    return ['status' => 'skipped', 'message' => 'No outstanding balance.'];
                }

                $amount = $data['mode'] === 'full'
                    ? $balance
                    : min((float) $data['amount'], $balance);

                if ($amount <= 0) {
                    return ['status' => 'skipped', 'message' => 'Amount is zero.'];
                }

                $ref = 'PAY-C-'.$customer->id.'-'.now()->format('ymdHis');
                $customer->receivePayment($amount, $ref, $data['description'] ?? 'Bulk customer collection', $request->user()->id);

                // Double entry, identical to the single-collection endpoint: the
                // ledger row alone is not enough — without these posts the general
                // ledger drifts from AR on every bulk collection.
                AccountService::post('CASH', 'debit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);
                AccountService::post('AR', 'credit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);

                \App\Events\PaymentReceived::dispatch('customer', $customer, (float) $amount, $request->user());

                return ['status' => 'paid', 'amount' => $amount];
            },
            'customer collections'
        );
    }

    /**
     * Purchase history + ledger for a single customer.
     */
    public function history(Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $orders = $customer->orders()->withCount('items')->latest()->limit(25)->get();

        $ledger = $customer->ledgerEntries()->with('user:id,name')->latest()->limit(50)->get();

        return response()->json([
            'success' => true,
            'message' => 'Customer history retrieved',
            'data' => [
                'customer' => $customer,
                'total_purchases' => (float) $customer->orders()->sum('total'),
                'orders' => $orders,
                'ledger' => $ledger,
            ],
        ]);
    }

    /**
     * Loyalty points balance + ledger history for a customer (both roles: the
     * cashier needs it at checkout to redeem, the admin for reporting).
     */
    public function loyalty(Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $entries = $customer->loyaltyEntries()->with('user:id,name')->latest()->limit(100)->get();

        $earned = (int) $entries->where('type', 'earned')->sum('points');
        $redeemed = (int) $entries->where('type', 'redeemed')->sum('points');

        return response()->json([
            'success' => true,
            'message' => 'Customer loyalty retrieved',
            'data' => [
                'customer' => $customer->load('group:id,name'),
                'balance' => (int) $customer->loyalty_points,
                'total_earned' => $earned,
                'total_redeemed' => abs($redeemed),
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Customer account statement: chronological ledger with running balance,
     * totals, and the effective credit limit. Optionally date-bounded.
     */
    public function statement(Request $request, Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $from = $request->filled('from') ? $request->date('from')->startOfDay() : null;
        $to = $request->filled('to') ? $request->date('to')->endOfDay() : null;

        $entries = $customer->ledgerEntries()->with('user:id,name')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderBy('created_at')->get();

        $sales = number_format(round((float) $entries->where('type', 'sale')->sum('amount'), 2), 2, '.', '');
        $payments = number_format(round((float) $entries->where('type', 'payment')->sum('amount'), 2), 2, '.', '');

        return response()->json([
            'success' => true,
            'message' => 'Customer statement retrieved',
            'data' => [
                'customer' => $customer->load('group:id,name'),
                'credit_limit' => $customer->effectiveCreditLimit(),
                'is_over_credit_limit' => $customer->isOverCreditLimit(),
                'outstanding' => $customer->balance,
                'total_sales' => $sales,
                'total_payments' => $payments,
                'loyalty_points' => $customer->loyalty_points,
                'total_spent' => $customer->total_spent,
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Record a payment (partial or full) against a customer's udhaar balance.
     */
    public function recordPayment(Request $request, Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
        ]);

        $amount = round((float) $data['amount'], 2);
        $balance = (float) $customer->balance;

        if ($amount > $balance) {
            return response()->json([
                'success' => false,
                'message' => "Payment exceeds the outstanding balance ({$balance}).",
            ], 422);
        }

        $entry = DB::transaction(function () use ($customer, $amount, $request) {
            // Lock the route-bound row by its primary key. Calling
            // lockForUpdate() on a model INSTANCE drops the where-clause (it
            // becomes `select * from customers for update`), so we re-query
            // by key here.
            $customer = Customer::whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            $ref = 'PAY-C-'.$customer->id.'-'.now()->format('ymdHis');

            $entry = $customer->receivePayment($amount, $ref, $request->input('description', 'Payment received'), $request->user()->id);

            // Double entry: cash drawer (debit) and accounts receivable (credit).
            AccountService::post('CASH', 'debit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);
            AccountService::post('AR', 'credit', $amount, now()->toDateString(), 'Payment from '.$customer->name, $ref, $request->user()->id);

            return $entry;
        });

        \App\Events\PaymentReceived::dispatch('customer', $customer, (float) $amount, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded',
            'data' => ['entry' => $entry, 'customer' => $customer->fresh()],
        ], 201);
    }

    private function meta($paginator)
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
