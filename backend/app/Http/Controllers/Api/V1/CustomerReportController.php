<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\PosOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CustomerReportController extends Controller
{
    use GuardsBusinessType;

    /**
     * Customer overview summary cards (scoped to the active business).
     */
    public function overview()
    {
        $total = Customer::inActiveBusiness()->count();
        $active = Customer::inActiveBusiness()->has('orders')->count();
        $newThisMonth = Customer::inActiveBusiness()->where('created_at', '>=', Carbon::now()->startOfMonth())->count();
        $purchases = (float) PosOrder::inActiveBusiness()->where('status', 'paid')->whereNotNull('customer_id')->sum('total');
        $outstanding = (float) Customer::inActiveBusiness()->sum('balance');
        $payments = (float) CustomerLedgerEntry::where('type', 'payment')
            ->whereHas('customer', fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->sum('amount');

        return response()->json([
            'success' => true,
            'message' => 'Customer overview retrieved',
            'data' => [
                'total_customers' => $total,
                'active_customers' => $active,
                'new_customers' => $newThisMonth,
                'total_purchases' => $purchases,
                'outstanding_udhaar' => $outstanding,
                'payments_received' => $payments,
            ],
        ]);
    }

    /**
     * Per-customer performance report with filters, search and pagination.
     */
    public function performance(Request $request)
    {
        $query = Customer::inActiveBusiness()
            ->withCount('orders')
            ->withSum(['orders as total_purchases' => fn ($q) => $q->where('status', 'paid')], 'total')
            ->withSum(['ledgerEntries as total_payments' => fn ($q) => $q->where('type', 'payment')], 'amount')
            ->withMax(['orders as last_purchase_at' => fn ($q) => $q->where('status', 'paid')], 'created_at');

        if ($request->filled('q')) {
            $s = $request->string('q');
            $query->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
        }

        if ($request->filled('date_from') || $request->filled('date_to')) {
            $query->whereHas('orders', function ($q) use ($request) {
                $q->where('status', 'paid');
                if ($request->filled('date_from')) $q->whereDate('created_at', '>=', $request->string('date_from'));
                if ($request->filled('date_to')) $q->whereDate('created_at', '<=', $request->string('date_to'));
            });
        }

        if ($request->boolean('balance')) {
            $query->where('balance', '>', 0);
        }

        if ($request->boolean('has_orders')) {
            $query->has('orders');
        }

        if ($request->boolean('inactive')) {
            $days = max(1, (int) $request->input('inactive_days', 30));
            $query->whereDoesntHave('orders', fn ($q) => $q->where('created_at', '>=', Carbon::now()->subDays($days)));
        }

        $sort = in_array($request->input('sort'), ['name', 'total_purchases', 'total_payments', 'balance', 'orders_count'], true)
            ? $request->input('sort') : 'total_purchases';
        $dir = $request->input('dir') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $dir);

        $per = min(max((int) $request->input('per_page', 15), 1), 100);
        $paginator = $query->paginate($per)->withQueryString();

        $items = collect($paginator->items())->map(fn (Customer $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'orders_count' => $c->orders_count,
            'total_purchases' => (float) ($c->total_purchases ?? 0),
            'total_payments' => (float) ($c->total_payments ?? 0),
            'balance' => (float) $c->balance,
            'last_purchase_at' => $c->last_purchase_at,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Customer performance report retrieved',
            'data' => [
                'items' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Full purchase + payment history for one customer.
     */
    public function history(Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $orders = $customer->orders()
            ->with('items')
            ->withCount('items')
            ->latest()
            ->limit(100)
            ->get();

        $ledger = $customer->ledgerEntries()->latest()->limit(100)->get();

        return response()->json([
            'success' => true,
            'message' => 'Customer purchase history retrieved',
            'data' => [
                'customer' => $customer,
                'total_purchases' => (float) $customer->orders()->where('status', 'paid')->sum('total'),
                'orders' => $orders,
                'ledger' => $ledger,
            ],
        ]);
    }

    /**
     * Top customers by total purchase value.
     */
    public function top()
    {
        $limit = min(max((int) request()->input('limit', 10), 1), 50);

        $customers = Customer::inActiveBusiness()
            ->withSum(['orders as total_purchases' => fn ($q) => $q->where('status', 'paid')], 'total')
            ->withCount('orders')
            ->orderByDesc('total_purchases')
            ->limit($limit)
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'orders_count' => $c->orders_count,
                'total_purchases' => (float) ($c->total_purchases ?? 0),
                'balance' => (float) $c->balance,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Top customers retrieved',
            'data' => $customers,
        ]);
    }

    /**
     * Customers with an outstanding balance.
     */
    public function outstanding()
    {
        $customers = Customer::inActiveBusiness()->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->limit(100)
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'balance' => (float) $c->balance,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Customers with outstanding balances retrieved',
            'data' => $customers,
        ]);
    }

    /**
     * Customers with no recent purchases (inactive).
     */
    public function inactive()
    {
        $days = min(max((int) request()->input('days', 30), 1), 365);

        $customers = Customer::inActiveBusiness()->whereDoesntHave('orders', fn ($q) => $q->where('created_at', '>=', Carbon::now()->subDays($days)))
            ->withCount('orders')
            ->orderBy('name')
            ->limit(100)
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'orders_count' => $c->orders_count,
                'last_purchase_at' => $c->orders()->latest()->value('created_at'),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Inactive customers retrieved',
            'data' => $customers,
        ]);
    }
}
