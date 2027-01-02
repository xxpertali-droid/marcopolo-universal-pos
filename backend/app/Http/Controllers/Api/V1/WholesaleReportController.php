<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\DistributorCommission;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SalesOrder;
use App\Models\SalesOrderShipment;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Services\Wholesale\WholesaleCreditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Wholesale reporting suite: sales, distributor sales, outstanding, warehouse
 * valuation, stock movement, sales-rep performance, delivery performance,
 * credit aging, product profitability, commissions and expiry.
 */
class WholesaleReportController extends Controller
{
    public function __construct(private WholesaleCreditService $credit) {}

    // ---- Sales -------------------------------------------------------------

    public function sales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $summary = $this->salesAggregate($from, $to);
        $byCustomer = $this->salesByCustomer($from, $to);
        $byProduct = $this->productProfitabilityRows($from, $to)->take(50)->values();

        return response()->json([
            'success' => true,
            'message' => 'Wholesale sales report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'summary' => $summary,
                'by_customer' => $byCustomer,
                'by_product' => $byProduct,
            ],
        ]);
    }

    public function distributorSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $distributors = Customer::inActiveBusiness()->where('is_distributor', true)->get();

        $rows = $distributors->map(function (Customer $c) use ($from, $to) {
            $orders = PosOrder::where('customer_id', $c->id)
                ->where('status', 'paid')
                ->whereBetween('created_at', [$from, $to]);

            $sales = (float) (clone $orders)->sum('total');
            $commission = (float) DistributorCommission::where('customer_id', $c->id)
                ->whereBetween('created_at', [$from, $to])
                ->sum('commission_amount');

            return [
                'customer_id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'orders' => (clone $orders)->count(),
                'sales_total' => round($sales, 2),
                'commission_percent' => (float) $c->distributor_commission_percent,
                'commission_total' => round($commission, 2),
                'outstanding' => round((float) $c->balance, 2),
                'credit_limit' => $c->effectiveCreditLimit(),
            ];
        })->sortByDesc('sales_total')->values();

        return response()->json([
            'success' => true,
            'message' => 'Distributor sales report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
                'totals' => [
                    'sales_total' => round((float) $rows->sum('sales_total'), 2),
                    'commission_total' => round((float) $rows->sum('commission_total'), 2),
                    'outstanding' => round((float) $rows->sum('outstanding'), 2),
                ],
            ],
        ]);
    }

    public function productProfitability(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->productProfitabilityRows($from, $to);

        return response()->json([
            'success' => true,
            'message' => 'Product profitability report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
                'totals' => [
                    'units' => round((float) $rows->sum('units_sold'), 3),
                    'revenue' => round((float) $rows->sum('revenue'), 2),
                    'cost' => round((float) $rows->sum('cost'), 2),
                    'gross_profit' => round((float) $rows->sum('gross_profit'), 2),
                ],
            ],
        ]);
    }

    // ---- Outstanding / aging ----------------------------------------------

    public function customerOutstanding()
    {
        $rows = Customer::inActiveBusiness()
            ->where('balance', '>', 0)
            ->with('ledgerEntries')
            ->orderByDesc('balance')
            ->get()
            ->map(function (Customer $c) {
                $aging = $this->credit->ageEntries($c->ledgerEntries);

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'phone' => $c->phone,
                    'balance' => round((float) $c->balance, 2),
                    'credit_limit' => $c->effectiveCreditLimit(),
                    'credit_due_days' => (int) $c->credit_due_days,
                    'credit_hold' => (bool) $c->credit_hold,
                    'is_over_credit_limit' => $c->isOverCreditLimit(),
                    ...$aging,
                ];
            })->values();

        return response()->json([
            'success' => true,
            'message' => 'Customer outstanding',
            'data' => ['rows' => $rows, 'total' => round((float) $rows->sum('balance'), 2)],
        ]);
    }

    public function supplierOutstanding()
    {
        $rows = Supplier::inActiveBusiness()
            ->where('payable', '>', 0)
            ->with('ledgerEntries')
            ->orderByDesc('payable')
            ->get()
            ->map(function (Supplier $s) {
                $aging = $this->credit->ageEntries($s->ledgerEntries);

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'phone' => $s->phone,
                    'payable' => round((float) $s->payable, 2),
                    'payment_terms_days' => (int) $s->payment_terms_days,
                    ...$aging,
                ];
            })->values();

        return response()->json([
            'success' => true,
            'message' => 'Supplier outstanding',
            'data' => ['rows' => $rows, 'total' => round((float) $rows->sum('payable'), 2)],
        ]);
    }

    public function creditAging(Request $request)
    {
        $asOf = $request->filled('as_of') ? Carbon::parse($request->string('as_of'))->startOfDay() : now()->startOfDay();

        $receivables = Customer::inActiveBusiness()->where('balance', '>', 0)->with('ledgerEntries')->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone,
                'balance' => round((float) $c->balance, 2),
                ...$this->credit->ageEntries($c->ledgerEntries, $asOf),
            ])->filter(fn ($r) => $r['total'] > 0)->values();

        $payables = Supplier::inActiveBusiness()->where('payable', '>', 0)->with('ledgerEntries')->get()
            ->map(fn (Supplier $s) => [
                'id' => $s->id, 'name' => $s->name, 'phone' => $s->phone,
                'payable' => round((float) $s->payable, 2),
                ...$this->credit->ageEntries($s->ledgerEntries, $asOf),
            ])->filter(fn ($r) => $r['total'] > 0)->values();

        $sum = fn ($rows, $key) => round((float) $rows->sum($key), 2);
        $totals = fn ($rows) => [
            'total' => $sum($rows, 'total'),
            'current' => $sum($rows, 'current'),
            'days_1_30' => $sum($rows, 'days_1_30'),
            'days_31_60' => $sum($rows, 'days_31_60'),
            'days_61_90' => $sum($rows, 'days_61_90'),
            'days_90_plus' => $sum($rows, 'days_90_plus'),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Credit aging',
            'data' => [
                'as_of' => $asOf->toDateString(),
                'receivables' => ['rows' => $receivables, 'totals' => $totals($receivables)],
                'payables' => ['rows' => $payables, 'totals' => $totals($payables)],
            ],
        ]);
    }

    // ---- Warehouse valuation / movement ------------------------------------

    public function warehouseValuation()
    {
        $products = Product::where('is_active', true)
            ->where('tracks_stock', true)
            ->where(Setting::activeBusinessScope())
            ->get(['id', 'name', 'sku', 'stock_quantity', 'purchase_price']);

        $cost = $products->mapWithKeys(fn ($p) => [$p->id => $p->costPrice()]);

        $byWarehouse = Branch::orderBy('name')->get()->map(function (Branch $b) use ($cost) {
            $stocks = BranchStock::where('branch_id', $b->id)->whereIn('product_id', $cost->keys())->get();

            return [
                'branch_id' => $b->id,
                'warehouse' => $b->name,
                'units' => round((float) $stocks->sum('quantity'), 3),
                'value' => round($stocks->sum(fn ($s) => (float) $s->quantity * (float) ($cost[$s->product_id] ?? 0)), 2),
            ];
        })->values();

        $allocated = (float) BranchStock::whereIn('product_id', $cost->keys())->sum('quantity');
        $totalQty = (float) $products->sum('stock_quantity');
        $poolQty = max(0, $totalQty - $allocated);
        $avgCost = (float) ($products->avg(fn ($p) => $p->costPrice()) ?? 0);

        $byWarehouse->prepend([
            'branch_id' => null,
            'warehouse' => 'Main Warehouse (pool)',
            'units' => round($poolQty, 3),
            'value' => round($poolQty * $avgCost, 2),
        ]);

        $items = $products->map(fn (Product $p) => [
            'product_id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'quantity' => round((float) $p->stock_quantity, 3),
            'unit_cost' => $p->costPrice(),
            'value' => round((float) $p->stock_quantity * $p->costPrice(), 2),
        ])->sortByDesc('value')->values();

        return response()->json([
            'success' => true,
            'message' => 'Warehouse valuation',
            'data' => [
                'total_units' => round($totalQty, 3),
                'total_value' => round((float) $items->sum('value'), 2),
                'by_warehouse' => $byWarehouse,
                'items' => $items,
            ],
        ]);
    }

    public function stockMovement(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = StockAdjustment::with('product:id,name,sku', 'user:id,name')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (StockAdjustment $a) => [
                'id' => $a->id,
                'product_id' => $a->product_id,
                'product' => $a->product?->name,
                'sku' => $a->product?->sku,
                'type' => $a->type,
                'quantity_change' => (float) $a->quantity_change,
                'stock_before' => (float) $a->stock_before,
                'stock_after' => (float) $a->stock_after,
                'reason' => $a->reason,
                'user' => $a->user?->name,
                'created_at' => $a->created_at,
            ]);

        $summary = StockAdjustment::whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('type, COUNT(*) as count, SUM(quantity_change) as net_change')
            ->groupBy('type')
            ->get()
            ->map(fn ($r) => ['type' => $r->type, 'count' => (int) $r->count, 'net_change' => round((float) $r->net_change, 3)]);

        $transfers = StockTransfer::whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->whereBetween('created_at', [$from, $to])
            ->count();

        return response()->json([
            'success' => true,
            'message' => 'Stock movement',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'summary' => $summary,
                'transfers_count' => $transfers,
                'rows' => $rows,
            ],
        ]);
    }

    // ---- Sales rep performance --------------------------------------------

    public function salesRepPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = Salesman::where(Setting::activeBusinessScope())
            ->with('territory:id,name')
            ->get()
            ->map(function (Salesman $s) use ($from, $to) {
                $orders = PosOrder::whereHas('customer', fn ($q) => $q->where('salesman_id', $s->id))
                    ->where('status', 'paid')
                    ->whereBetween('created_at', [$from, $to]);

                $sales = (float) (clone $orders)->sum('total');
                $commission = (float) DistributorCommission::where('salesman_id', $s->id)
                    ->whereBetween('created_at', [$from, $to])
                    ->sum('commission_amount');
                $target = (float) $s->monthly_target;

                return [
                    'salesman_id' => $s->id,
                    'name' => $s->name,
                    'phone' => $s->phone,
                    'territory' => $s->territory?->name,
                    'customers' => Customer::inActiveBusiness()->where('salesman_id', $s->id)->count(),
                    'orders' => (clone $orders)->count(),
                    'sales_total' => round($sales, 2),
                    'commission_percent' => (float) $s->commission_percent,
                    'commission_total' => round($commission, 2),
                    'monthly_target' => $target,
                    'target_attainment_percent' => $target > 0 ? round($sales / $target * 100, 2) : null,
                ];
            })
            ->sortByDesc('sales_total')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Sales representative performance',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
                'totals' => [
                    'orders' => (int) $rows->sum('orders'),
                    'sales_total' => round((float) $rows->sum('sales_total'), 2),
                    'commission_total' => round((float) $rows->sum('commission_total'), 2),
                ],
            ],
        ]);
    }

    // ---- Delivery performance ---------------------------------------------

    public function deliveryPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $shipments = SalesOrderShipment::with('order:id,order_number,required_date', 'vehicle:id,name,plate_number')
            ->whereBetween('created_at', [$from, $to])
            ->get();

        $delivered = $shipments->where('status', 'delivered');
        $onTime = $delivered->filter(function (SalesOrderShipment $s) {
            $required = $s->order?->required_date;

            return $required && $s->delivered_at && $s->delivered_at->startOfDay()->lte($required->copy()->endOfDay());
        });

        $avgHours = $delivered->filter(fn ($s) => $s->dispatched_at && $s->delivered_at)
            ->avg(fn ($s) => $s->dispatched_at->diffInHours($s->delivered_at));

        $byVehicle = $shipments->groupBy(fn ($s) => $s->vehicle?->name ?? 'Unassigned')
            ->map(fn ($group, $name) => [
                'vehicle' => $name,
                'shipments' => $group->count(),
                'delivered' => $group->where('status', 'delivered')->count(),
            ])->values();

        $rows = $shipments->sortByDesc('id')->take(200)->map(fn (SalesOrderShipment $s) => [
            'id' => $s->id,
            'shipment_number' => $s->shipment_number,
            'order_number' => $s->order?->order_number,
            'status' => $s->status,
            'vehicle' => $s->vehicle?->name,
            'required_date' => $s->order?->required_date?->toDateString(),
            'dispatched_at' => $s->dispatched_at,
            'delivered_at' => $s->delivered_at,
            'on_time' => $s->status === 'delivered' && $onTime->contains('id', $s->id),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Delivery performance',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'summary' => [
                    'shipments' => $shipments->count(),
                    'delivered' => $delivered->count(),
                    'dispatched' => $shipments->where('status', 'dispatched')->count(),
                    'pending' => $shipments->whereIn('status', ['pending', 'picking', 'packed'])->count(),
                    'on_time' => $onTime->count(),
                    'late' => max(0, $delivered->count() - $onTime->count()),
                    'on_time_percent' => $delivered->count() > 0 ? round($onTime->count() / $delivered->count() * 100, 2) : null,
                    'avg_delivery_hours' => $avgHours !== null ? round((float) $avgHours, 2) : null,
                ],
                'by_vehicle' => $byVehicle,
                'rows' => $rows,
            ],
        ]);
    }

    // ---- Commissions -------------------------------------------------------

    public function commissions(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = DistributorCommission::with('salesman:id,name', 'customer:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $bySalesman = $rows->groupBy(fn ($c) => $c->salesman?->name ?? 'Unassigned')
            ->map(fn ($group, $name) => [
                'salesman' => $name,
                'count' => $group->count(),
                'base_amount' => round((float) $group->sum('base_amount'), 2),
                'commission_amount' => round((float) $group->sum('commission_amount'), 2),
                'pending' => round((float) $group->where('status', 'pending')->sum('commission_amount'), 2),
                'paid' => round((float) $group->where('status', 'paid')->sum('commission_amount'), 2),
            ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Commissions report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
                'by_salesman' => $bySalesman,
                'total_commission' => round((float) $rows->sum('commission_amount'), 2),
            ],
        ]);
    }

    /**
     * Approve / mark a commission row paid.
     */
    public function updateCommissionStatus(Request $request, DistributorCommission $commission)
    {
        if ($commission->business_type && $commission->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This commission belongs to another business type.');
        }

        $data = $request->validate([
            'status' => ['required', \Illuminate\Validation\Rule::in(DistributorCommission::STATUSES)],
        ]);

        try {
            $commission = app(\App\Services\Wholesale\WholesaleCommissionService::class)
                ->updateStatus($commission, $data['status'], $request->user()->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Commission updated', 'data' => $commission]);
    }

    // ---- Expiry ------------------------------------------------------------

    public function expiry()
    {
        $today = now()->startOfDay();
        $batches = ProductBatch::with('product:id,name,sku', 'branch:id,name')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->orderBy('expiry_date')
            ->limit(500)
            ->get()
            ->map(function (ProductBatch $b) use ($today) {
                $days = (int) $today->diffInDays($b->expiry_date->copy()->startOfDay(), false);

                return [
                    'id' => $b->id,
                    'product' => $b->product?->name,
                    'sku' => $b->product?->sku,
                    'batch_number' => $b->batch_number,
                    'branch' => $b->branch?->name,
                    'expiry_date' => $b->expiry_date->toDateString(),
                    'days_to_expiry' => $days,
                    'quantity' => (float) $b->quantity,
                    'stock_value' => round((float) $b->quantity * (float) $b->cost_price, 2),
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Expiry report',
            'data' => [
                'rows' => $batches,
                'expired_count' => $batches->where('days_to_expiry', '<', 0)->count(),
                'expiring_30_count' => $batches->where('days_to_expiry', '>=', 0)->where('days_to_expiry', '<=', 30)->count(),
            ],
        ]);
    }

    // ---- Helpers -----------------------------------------------------------

    private function range(Request $request): array
    {
        $from = $request->filled('from')
            ? Carbon::parse($request->string('from'))->startOfDay()
            : Carbon::today()->subDays(30)->startOfDay();
        $to = $request->filled('to')
            ? Carbon::parse($request->string('to'))->endOfDay()
            : Carbon::today()->endOfDay();

        return [$from, $to];
    }

    private function salesAggregate(Carbon $from, Carbon $to): array
    {
        $orders = PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from, $to]);

        $revenue = round((float) (clone $orders)->sum('total'), 2);
        $discount = round((float) (clone $orders)->sum('discount_amount'), 2);
        $cogs = $this->cogsBetween($from, $to);
        $qty = (float) PosOrderItem::whereIn('pos_order_id', (clone $orders)->pluck('id'))->sum('quantity');

        return [
            'orders_count' => (clone $orders)->count(),
            'revenue' => $revenue,
            'discount' => $discount,
            'units_sold' => round($qty, 3),
            'cogs' => round($cogs, 2),
            'gross_profit' => round($revenue - $cogs, 2),
            'margin_percent' => $revenue > 0 ? round(($revenue - $cogs) / $revenue * 100, 2) : null,
            'average_order_value' => (clone $orders)->count() > 0 ? round($revenue / (clone $orders)->count(), 2) : 0.0,
        ];
    }

    private function salesByCustomer(Carbon $from, Carbon $to)
    {
        return DB::table('pos_orders as o')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('o.status', 'paid')
            ->whereBetween('o.created_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('o.business_type')->orWhere('o.business_type', Setting::activeBusinessType()))
            ->groupBy('o.customer_id', 'c.name')
            ->selectRaw("o.customer_id, COALESCE(c.name, 'Walk-in') as name, COUNT(*) as orders, SUM(o.total) as sales_total")
            ->orderByDesc('sales_total')
            ->limit(100)
            ->get()
            ->map(fn ($r) => [
                'customer_id' => $r->customer_id,
                'name' => $r->name,
                'orders' => (int) $r->orders,
                'sales_total' => round((float) $r->sales_total, 2),
            ])->values();
    }

    private function productProfitabilityRows(Carbon $from, Carbon $to)
    {
        $rows = DB::table('pos_order_items as i')
            ->join('pos_orders as o', 'o.id', '=', 'i.pos_order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('o.status', 'paid')
            ->whereBetween('o.created_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('p.business_type')->orWhere('p.business_type', Setting::activeBusinessType()))
            ->groupBy('p.id', 'p.name', 'p.sku')
            ->selectRaw('p.id as product_id, p.name, p.sku, SUM(i.quantity) as units_sold, SUM(i.line_total) as revenue, SUM(i.quantity * COALESCE(p.avg_cost, p.purchase_price)) as cost')
            ->get();

        return $rows->map(function ($r) {
            $revenue = round((float) $r->revenue, 2);
            $cost = round((float) $r->cost, 2);

            return [
                'product_id' => $r->product_id,
                'name' => $r->name,
                'sku' => $r->sku,
                'units_sold' => round((float) $r->units_sold, 3),
                'revenue' => $revenue,
                'cost' => $cost,
                'gross_profit' => round($revenue - $cost, 2),
                'margin_percent' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 2) : null,
            ];
        })->sortByDesc('gross_profit')->values();
    }

    private function cogsBetween(Carbon $from, Carbon $to): float
    {
        return (float) DB::table('pos_order_items as i')
            ->join('pos_orders as o', 'o.id', '=', 'i.pos_order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('o.status', 'paid')
            ->whereBetween('o.created_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('p.business_type')->orWhere('p.business_type', Setting::activeBusinessType()))
            ->selectRaw('COALESCE(SUM(i.quantity * COALESCE(p.avg_cost, p.purchase_price)), 0) as cogs')
            ->value('cogs');
    }
}
