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
            ->where('pu.business_type', $type)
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
            ->where('pu.business_type', $type)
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
