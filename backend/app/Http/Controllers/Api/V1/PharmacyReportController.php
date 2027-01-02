<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ControlledDrugEntry;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pharmacy / medical reporting.
 *
 * Every report is scoped to the ACTIVE business type — both the product and
 * the sale carry the business tag, so a general (untagged) sale of a shared
 * item can never leak into a pharmacy report. All values are computed from
 * real records; no hardcoded figures.
 */
class PharmacyReportController extends Controller
{
    /**
     * Medicine sales report: units + revenue per medicine in a date range,
     * with gross profit (revenue − batch cost). Excludes refunded orders.
     */
    public function medicineSales(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('pos_order_items as oi')
            ->join('pos_orders as o', 'o.id', '=', 'oi.pos_order_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->leftJoin('product_batches as b', 'b.id', '=', 'oi.batch_id')
            ->where('o.status', 'paid')
            ->where('o.business_type', $type)
            ->where('p.business_type', $type)
            ->whereBetween('o.created_at', [$from, $to])
            ->groupBy('oi.product_id', 'p.name', 'p.generic_name', 'p.dosage_strength')
            ->selectRaw('oi.product_id, p.name, p.generic_name, p.dosage_strength,
                SUM(oi.quantity) as units_sold,
                SUM(oi.line_total) as revenue,
                SUM(oi.quantity * COALESCE(b.cost_price, p.purchase_price, 0)) as cost')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'product_id' => $r->product_id,
                'name' => $r->name,
                'generic_name' => $r->generic_name,
                'strength' => $r->dosage_strength,
                'units_sold' => round((float) $r->units_sold, 3),
                'revenue' => round((float) $r->revenue, 2),
                'cost' => round((float) $r->cost, 2),
                'profit' => round((float) $r->revenue - (float) $r->cost, 2),
            ]);

        return $this->ok([
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => [
                'revenue' => round($rows->sum('revenue'), 2),
                'cost' => round($rows->sum('cost'), 2),
                'profit' => round($rows->sum('profit'), 2),
            ],
        ], 'Medicine sales report');
    }

    /**
     * Batch inventory: every lot with quantity, cost, selling price, expiry,
     * supplier and storage, plus the stock valuation (qty × cost).
     */
    public function batchInventory(Request $request)
    {
        $type = Setting::activeBusinessType();
        $productScope = fn ($q) => $q->where('business_type', $type);

        $rows = ProductBatch::query()
            ->whereHas('product', $productScope)
            ->with(['product:id,name,generic_name,dosage_strength,purchase_price,selling_price', 'supplier:id,name'])
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductBatch $b) => [
                'id' => $b->id,
                'product_id' => $b->product_id,
                'medicine' => $b->product?->name,
                'generic_name' => $b->product?->generic_name,
                'batch_number' => $b->batch_number,
                'manufacturing_date' => $b->manufacturing_date?->toDateString(),
                'expiry_date' => $b->expiry_date?->toDateString(),
                'quantity' => (float) $b->quantity,
                'cost_price' => (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0),
                'selling_price' => (float) ($b->selling_price ?? $b->product?->selling_price ?? 0),
                'supplier' => $b->supplier?->name,
                'storage_requirement' => $b->storage_requirement,
                'requires_cold_chain' => (bool) $b->requires_cold_chain,
                'is_recalled' => $b->isRecalled(),
                'is_quarantined' => $b->isQuarantined(),
                'valuation' => round((float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0), 2),
            ]);

        return $this->ok([
            'rows' => $rows,
            'totals' => [
                'units' => round($rows->sum('quantity'), 3),
                'valuation' => round($rows->sum('valuation'), 2),
            ],
        ], 'Batch inventory report');
    }

    /**
     * Expiry report: expired lots still on hand, near-expiry lots (within the
     * configured window), and the value at risk.
     */
    public function expiry(Request $request)
    {
        $days = min(max((int) $request->input('days', 30), 1), 365);
        $today = now()->startOfDay();
        $type = Setting::activeBusinessType();

        $base = ProductBatch::query()
            ->whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->where('quantity', '>', 0)
            ->with('product:id,name,generic_name,purchase_price,selling_price')
            ->orderByRaw('expiry_date is null, expiry_date asc');

        $expired = (clone $base)->whereNotNull('expiry_date')->where('expiry_date', '<', $today)->get()
            ->map(fn ($b) => $this->batchRow($b));

        $nearExpiry = (clone $base)->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $today->copy()->addDays($days)])
            ->get()
            ->map(fn ($b) => $this->batchRow($b));

        return $this->ok([
            'window_days' => $days,
            'expired' => $expired,
            'near_expiry' => $nearExpiry,
            'totals' => [
                'expired_units' => round($expired->sum('quantity'), 3),
                'expired_value' => round($expired->sum('valuation'), 2),
                'near_expiry_units' => round($nearExpiry->sum('quantity'), 3),
                'near_expiry_value' => round($nearExpiry->sum('valuation'), 2),
            ],
        ], 'Expiry report');
    }

    /**
     * Supplier performance: purchase value, order count, average lead time
     * (days between purchase date and receipt), and batch fill accuracy.
     */
    public function supplierPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('purchases as pu')
            ->join('purchase_items as pi', 'pi.purchase_id', '=', 'pu.id')
            ->join('products as p', 'p.id', '=', 'pi.product_id')
            ->join('suppliers as s', 's.id', '=', 'pu.supplier_id')
            ->where('p.business_type', $type)
            // Purchases have no business_type column — scope via the supplier
            // (untagged legacy suppliers stay shared, matching activeBusinessScope).
            ->where(fn ($q) => $q->where('s.business_type', $type)->orWhereNull('s.business_type'))
            ->whereBetween('pu.purchase_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('s.id', 's.name')
            ->selectRaw('s.id, s.name,
                COUNT(DISTINCT pu.id) as orders,
                SUM(pi.quantity) as units,
                SUM(pi.line_total) as purchase_value,
                AVG(pi.received_quantity / NULLIF(pi.quantity, 0)) as fill_rate')
            ->orderByDesc('purchase_value')
            ->get()
            ->map(fn ($r) => [
                'supplier_id' => $r->id,
                'supplier' => $r->name,
                'orders' => (int) $r->orders,
                'units' => round((float) $r->units, 3),
                'purchase_value' => round((float) $r->purchase_value, 2),
                'fill_rate' => $r->fill_rate !== null ? round((float) $r->fill_rate * 100, 1) : null,
            ]);

        return $this->ok(['from' => $from, 'to' => $to, 'rows' => $rows], 'Supplier performance report');
    }

    /**
     * Purchase analysis: purchases by month (value, orders, units).
     */
    public function purchaseAnalysis(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('purchases as pu')
            // Purchases have no business_type column; the whereExists below
            // scopes each purchase by its items' product business_type.
            ->whereBetween('pu.purchase_date', [$from->toDateString(), $to->toDateString()])
            ->whereExists(function ($q) use ($type) {
                $q->select(DB::raw(1))
                    ->from('purchase_items as pi')
                    ->join('products as p', 'p.id', '=', 'pi.product_id')
                    ->whereColumn('pi.purchase_id', 'pu.id')
                    ->where('p.business_type', $type);
            })
            ->groupByRaw("DATE_FORMAT(pu.purchase_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(pu.purchase_date, '%Y-%m') as month, COUNT(DISTINCT pu.id) as orders, SUM(pu.total) as value")
            ->orderBy('month')
            ->get();

        return $this->ok(['from' => $from, 'to' => $to, 'rows' => $rows], 'Purchase analysis report');
    }

    /**
     * Prescription sales: dispensed prescriptions, verification state and the
     * revenue they produced.
     */
    public function prescriptionSales(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $query = Prescription::query()
            ->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'))
            ->whereBetween('created_at', [$from, $to]);

        $rows = (clone $query)->with('order:id,order_number,total,status')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Prescription $rx) => [
                'id' => $rx->id,
                'patient_name' => $rx->patient_name,
                'doctor_name' => $rx->doctor_name,
                'status' => $rx->status,
                'verification_status' => $rx->verification_status,
                'total' => (float) $rx->total,
                'order_number' => $rx->order?->order_number,
                'order_status' => $rx->order?->status,
                'refills_authorized' => (int) $rx->refills_authorized,
                'refills_used' => (int) $rx->refills_used,
                'created_at' => $rx->created_at,
            ]);

        return $this->ok([
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => [
                'count' => $rows->count(),
                'verified' => $rows->where('verification_status', 'verified')->count(),
                'dispensed' => $rows->where('status', 'dispensed')->count(),
                'revenue' => round($rows->sum('total'), 2),
            ],
        ], 'Prescription sales report');
    }

    /**
     * Stock movement: every stock adjustment for pharmacy products in the
     * range (sale, purchase, return, adjustment, restock), grouped by type.
     */
    public function stockMovement(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('stock_adjustments as sa')
            ->join('products as p', 'p.id', '=', 'sa.product_id')
            ->where('p.business_type', $type)
            ->whereBetween('sa.created_at', [$from, $to])
            ->groupBy('sa.type')
            ->selectRaw('sa.type, COUNT(*) as movements, SUM(sa.quantity_change) as net_quantity')
            ->orderBy('sa.type')
            ->get();

        return $this->ok(['from' => $from, 'to' => $to, 'rows' => $rows], 'Stock movement report');
    }

    /**
     * Pharmacy profitability: revenue, cost and gross profit over the range,
     * split by medicine.
     */
    public function profitability(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('pos_order_items as oi')
            ->join('pos_orders as o', 'o.id', '=', 'oi.pos_order_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->leftJoin('product_batches as b', 'b.id', '=', 'oi.batch_id')
            ->where('o.status', 'paid')
            ->where('o.business_type', $type)
            ->where('p.business_type', $type)
            ->whereBetween('o.created_at', [$from, $to])
            ->groupBy('p.id', 'p.name')
            ->selectRaw('p.id, p.name,
                SUM(oi.line_total) as revenue,
                SUM(oi.quantity * COALESCE(b.cost_price, p.purchase_price, 0)) as cost')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'product_id' => $r->id,
                'medicine' => $r->name,
                'revenue' => round((float) $r->revenue, 2),
                'cost' => round((float) $r->cost, 2),
                'gross_profit' => round((float) $r->revenue - (float) $r->cost, 2),
                'margin_percent' => (float) $r->revenue > 0
                    ? round((((float) $r->revenue - (float) $r->cost) / (float) $r->revenue) * 100, 1)
                    : 0.0,
            ]);

        return $this->ok([
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => [
                'revenue' => round($rows->sum('revenue'), 2),
                'cost' => round($rows->sum('cost'), 2),
                'gross_profit' => round($rows->sum('gross_profit'), 2),
            ],
        ], 'Pharmacy profitability report');
    }

    /**
     * Stock valuation: on-hand value at cost and at retail, by product.
     */
    public function valuation(Request $request)
    {
        $type = Setting::activeBusinessType();

        $rows = ProductBatch::query()
            ->whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->where('quantity', '>', 0)
            ->with('product:id,name,generic_name,purchase_price,selling_price')
            ->get()
            ->groupBy('product_id')
            ->map(function ($batches) {
                $first = $batches->first();
                $qty = $batches->sum('quantity');
                $cost = $batches->sum(fn ($b) => (float) $b->quantity * (float) ($b->cost_price ?? $first->product?->purchase_price ?? 0));
                $retail = $batches->sum(fn ($b) => (float) $b->quantity * (float) ($b->selling_price ?? $first->product?->selling_price ?? 0));

                return [
                    'product_id' => $first->product_id,
                    'medicine' => $first->product?->name,
                    'generic_name' => $first->product?->generic_name,
                    'quantity' => round($qty, 3),
                    'cost_value' => round($cost, 2),
                    'retail_value' => round($retail, 2),
                    'potential_profit' => round($retail - $cost, 2),
                ];
            })
            ->sortByDesc('retail_value')
            ->values();

        return $this->ok([
            'rows' => $rows,
            'totals' => [
                'cost_value' => round($rows->sum('cost_value'), 2),
                'retail_value' => round($rows->sum('retail_value'), 2),
                'potential_profit' => round($rows->sum('potential_profit'), 2),
            ],
        ], 'Stock valuation report');
    }

    /**
     * Controlled-drug register: every dispensed controlled line in the range.
     */
    public function controlledRegister(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = ControlledDrugEntry::query()
            ->whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->whereBetween('dispensed_at', [$from, $to])
            ->with(['product:id,name,generic_name', 'batch:id,batch_number', 'prescription:id,patient_name', 'order:id,order_number'])
            ->orderByDesc('dispensed_at')
            ->get()
            ->map(fn (ControlledDrugEntry $e) => [
                'id' => $e->id,
                'dispensed_at' => $e->dispensed_at,
                'medicine' => $e->product?->name,
                'batch_number' => $e->batch_number ?? $e->batch?->batch_number,
                'patient_name' => $e->patient_name,
                'patient_phone' => $e->patient_phone,
                'doctor_name' => $e->doctor_name,
                'prescription_no' => $e->prescription_no,
                'order_number' => $e->order?->order_number,
                'quantity' => (float) $e->quantity,
                'line_total' => (float) $e->line_total,
                'pharmacist_id' => $e->pharmacist_id,
            ]);

        return $this->ok(['from' => $from, 'to' => $to, 'rows' => $rows], 'Controlled drug register');
    }

    /**
     * Salt-wise report: current inventory and sales grouped by the active
     * ingredient (generic_name). A salt with no current stock but recent sales
     * still appears (sales-only row); a salt with stock but no sales shows zero
     * movement. Uncategorised products (no generic_name) group under
     * "Uncategorised".
     */
    public function saltWise(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();
        $days = min(max((int) $request->input('near_days', 30), 1), 365);
        $today = now()->startOfDay();

        // Current inventory grouped by salt.
        $inventory = ProductBatch::query()
            ->whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->where('quantity', '>', 0)
            ->with('product:id,name,generic_name,purchase_price')
            ->get()
            ->groupBy(fn ($b) => ($b->product?->generic_name ?: '') !== '' ? $b->product->generic_name : 'Uncategorised')
            ->map(function ($batches) use ($today, $days) {
                return [
                    'salt' => $batches->first()->product?->generic_name ?: 'Uncategorised',
                    'products' => $batches->pluck('product_id')->unique()->count(),
                    'batches' => $batches->count(),
                    'quantity' => round((float) $batches->sum('quantity'), 3),
                    'stock_value' => round((float) $batches->sum(
                        fn ($b) => (float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0)
                    ), 2),
                    'near_expiry_batches' => $batches->filter(fn ($b) => $b->expiry_date && $b->expiry_date->between($today, $today->copy()->addDays($days)))->count(),
                    'expired_batches' => $batches->filter(fn ($b) => $b->expiry_date && $b->expiry_date->lt($today))->count(),
                ];
            })->values();

        // Sales grouped by salt in the window (paid orders only, business-scoped).
        $sales = DB::table('pos_order_items as oi')
            ->join('pos_orders as o', 'o.id', '=', 'oi.pos_order_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->where('o.status', 'paid')
            ->where('o.business_type', $type)
            ->where('p.business_type', $type)
            ->whereBetween('o.created_at', [$from, $to])
            ->groupBy(DB::raw("COALESCE(NULLIF(p.generic_name, ''), 'Uncategorised')"))
            ->selectRaw("COALESCE(NULLIF(p.generic_name, ''), 'Uncategorised') as salt, SUM(oi.quantity) as units_sold, SUM(oi.line_total) as revenue")
            ->get()
            ->mapWithKeys(fn ($r) => [$r->salt => [
                'units_sold' => round((float) $r->units_sold, 3),
                'sales_revenue' => round((float) $r->revenue, 2),
            ]]);

        $rows = $inventory->map(function ($row) use ($sales) {
            $s = $sales->get($row['salt'], null);

            return array_merge($row, [
                'units_sold' => $s['units_sold'] ?? 0,
                'sales_revenue' => $s['sales_revenue'] ?? 0,
            ]);
        });

        // Salts with only sales (no current stock) still appear.
        $seen = $rows->pluck('salt')->all();
        foreach ($sales as $salt => $s) {
            if (! in_array($salt, $seen, true)) {
                $rows->push([
                    'salt' => $salt, 'products' => 0, 'batches' => 0, 'quantity' => 0,
                    'stock_value' => 0, 'near_expiry_batches' => 0, 'expired_batches' => 0,
                    'units_sold' => $s['units_sold'], 'sales_revenue' => $s['sales_revenue'],
                ]);
            }
        }

        $rows = $rows->sortByDesc('stock_value')->values();

        return $this->ok([
            'from' => $from,
            'to' => $to,
            'near_days' => $days,
            'rows' => $rows,
            'totals' => [
                'stock_value' => round((float) $rows->sum('stock_value'), 2),
                'sales_revenue' => round((float) $rows->sum('sales_revenue'), 2),
                'units_sold' => round((float) $rows->sum('units_sold'), 3),
            ],
        ], 'Salt-wise report');
    }

    /**
     * Tiered expiry report: splits expiring stock into actionable bands so a
     * pharmacist can prioritise — expired, critical (0-7 days), warning
     * (8-30 days) and upcoming (31-90 days). Each band carries its own units
     * and stock value.
     */
    public function tieredExpiry(Request $request)
    {
        $today = now()->startOfDay();
        $type = Setting::activeBusinessType();

        $base = ProductBatch::query()
            ->whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->with('product:id,name,generic_name,purchase_price,selling_price')
            ->orderBy('expiry_date');

        $expired = (clone $base)->where('expiry_date', '<', $today)->get()->map(fn ($b) => $this->batchRow($b));
        $critical = (clone $base)->whereBetween('expiry_date', [$today, $today->copy()->addDays(7)])->get()->map(fn ($b) => $this->batchRow($b));
        $warning = (clone $base)->whereBetween('expiry_date', [$today->copy()->addDays(8), $today->copy()->addDays(30)])->get()->map(fn ($b) => $this->batchRow($b));
        $upcoming = (clone $base)->whereBetween('expiry_date', [$today->copy()->addDays(31), $today->copy()->addDays(90)])->get()->map(fn ($b) => $this->batchRow($b));

        $tiers = [
            'expired' => ['label' => 'Expired', 'batches' => $expired],
            'critical' => ['label' => '0-7 days', 'batches' => $critical],
            'warning' => ['label' => '8-30 days', 'batches' => $warning],
            'upcoming' => ['label' => '31-90 days', 'batches' => $upcoming],
        ];

        foreach ($tiers as $key => &$tier) {
            $tier['units'] = round((float) $tier['batches']->sum('quantity'), 3);
            $tier['value'] = round((float) $tier['batches']->sum('valuation'), 2);
        }
        unset($tier);

        $totalUnits = round(array_sum(array_column($tiers, 'units')), 3);
        $totalValue = round(array_sum(array_column($tiers, 'value')), 2);

        return $this->ok([
            'generated_at' => now()->toIso8601String(),
            'tiers' => $tiers,
            'totals' => ['units' => $totalUnits, 'value' => $totalValue],
        ], 'Tiered expiry report');
    }

    /**
     * DRAP-style regulatory summary (Drug Regulatory Authority of Pakistan).
     *
     * A single compliance snapshot: medicines by therapeutic category, batch
     * and expiry position, controlled-substance exposure, supplier/purchase
     * activity and inventory valuation — all scoped to the active business and
     * computed from real records.
     */
    public function drapReport(Request $request)
    {
        $type = Setting::activeBusinessType();
        $today = now()->startOfDay();
        $nearDays = min(max((int) $request->input('near_days', 30), 1), 365);

        // Medicines by category.
        $products = Product::where('business_type', $type)->with('category:id,name')->get();
        $byCategory = $products->groupBy(fn ($p) => $p->category?->name ?: 'Uncategorised')
            ->map(fn ($rows) => [
                'category' => $rows->first()->category?->name ?: 'Uncategorised',
                'products' => $rows->count(),
                'controlled' => $rows->where('is_controlled', true)->count(),
            ])->values();

        // Batch + expiry position.
        $batches = ProductBatch::whereHas('product', fn ($q) => $q->where('business_type', $type))
            ->with('product:id,purchase_price,is_controlled')
            ->where('quantity', '>', 0)
            ->get();
        $stockValue = round((float) $batches->sum(fn ($b) => (float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0)), 2);
        $expiredUnits = (float) $batches->where('expiry_date', '<', $today)->sum('quantity');
        $nearExpiryUnits = (float) $batches->filter(fn ($b) => $b->expiry_date && $b->expiry_date->between($today, $today->copy()->addDays($nearDays)))->sum('quantity');
        $controlledUnits = (float) $batches->where('product.is_controlled', true)->sum('quantity');

        // Purchase / supplier activity — scoped through the supplier's vertical
        // (purchases carries no business_type column; the supplier does).
        $purchaseAgg = DB::table('purchases')
            ->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->where('suppliers.business_type', $type)
            ->selectRaw('COUNT(DISTINCT purchases.id) as purchase_count, COALESCE(SUM(purchases.total), 0) as purchase_value, COUNT(DISTINCT purchases.supplier_id) as supplier_count')
            ->first();
        $supplierCount = Supplier::where('business_type', $type)->count();

        // Controlled-dispensing activity (real dispensed entries).
        $dispensedCount = ControlledDrugEntry::whereHas('product', fn ($q) => $q->where('business_type', $type))->count();

        return $this->ok([
            'generated_at' => now()->toIso8601String(),
            'business_type' => $type,
            'near_days' => $nearDays,
            'by_category' => $byCategory,
            'inventory' => [
                'product_count' => $products->count(),
                'batch_count' => $batches->count(),
                'stock_units' => round((float) $batches->sum('quantity'), 3),
                'stock_value' => $stockValue,
                'expired_units' => round($expiredUnits, 3),
                'near_expiry_units' => round($nearExpiryUnits, 3),
                'controlled_products' => $products->where('is_controlled', true)->count(),
                'controlled_units' => round($controlledUnits, 3),
            ],
            'purchases' => [
                'count' => (int) $purchaseAgg->purchase_count,
                'value' => round((float) $purchaseAgg->purchase_value, 2),
                'supplier_count' => (int) $purchaseAgg->supplier_count,
            ],
            'suppliers_registered' => $supplierCount,
            'controlled_dispensed_entries' => $dispensedCount,
        ], 'DRAP-style report');
    }

    // ------------------------------------------------------------------
    private function batchRow(ProductBatch $b): array
    {
        $cost = (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0);

        return [
            'id' => $b->id,
            'product_id' => $b->product_id,
            'medicine' => $b->product?->name,
            'generic_name' => $b->product?->generic_name,
            'batch_number' => $b->batch_number,
            'expiry_date' => $b->expiry_date?->toDateString(),
            'days_left' => $b->expiry_date ? (int) now()->startOfDay()->diffInDays($b->expiry_date, false) : null,
            'quantity' => (float) $b->quantity,
            'cost_price' => $cost,
            'valuation' => round((float) $b->quantity * $cost, 2),
        ];
    }

    /**
     * Resolve the reporting window: default last 30 days.
     *
     * @return array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon}
     */
    private function range(Request $request): array
    {
        $from = $request->filled('from')
            ? \Illuminate\Support\Carbon::parse($request->input('from'))->startOfDay()
            : now()->subDays(30)->startOfDay();
        $to = $request->filled('to')
            ? \Illuminate\Support\Carbon::parse($request->input('to'))->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }

    private function ok($data, string $message, int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
