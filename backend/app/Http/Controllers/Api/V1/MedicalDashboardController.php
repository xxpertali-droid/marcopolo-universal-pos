<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Purchase;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Medical / Pharmacy dashboard analytics.
 *
 * Every value is computed from real records scoped to the active business type.
 * No hardcoded statistics. The base POS (products, sales, purchases, contacts)
 * is shared; the medical-specific KPIs (expiry, prescriptions, controlled) are
 * surfaced here for the Medical dashboard.
 *
 * Some shared tables do not carry business_type (prescriptions, purchases,
 * customers); those are scoped only when the column exists (additive-safe).
 */
class MedicalDashboardController extends Controller
{
    public function stats(Request $request)
    {
        $type = Setting::activeBusinessType();
        $today = now()->startOfDay();
        $alertDays = 30;

        $products = Product::query()->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'));

        $total = (clone $products)->count();
        $active = (clone $products)->where('is_active', true)->count();
        $lowStock = (clone $products)->whereColumn('stock_quantity', '<=', 'low_stock_threshold')->count();
        $outOfStock = (clone $products)->where('stock_quantity', '<=', 0)->count();
        $expired = (clone $products)->whereNotNull('expiry_date')->where('expiry_date', '<', $today)->count();
        $expiringSoon = (clone $products)->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $today->copy()->addDays($alertDays)])->count();
        $controlled = (clone $products)->where('is_controlled', true)->count();

        // Batch-level expiry (the FEFO source of truth) folded into the KPIs.
        // ProductBatch has no business_type column, so it is scoped through its
        // product (M3, security-reviewer 2026-12-15): a batch of another
        // business's product can never leak into this dashboard's expiry KPIs.
        $batchScope = fn ($q) => $q->whereHas('product', fn ($p) => $p->where(fn ($w) => $w->where('business_type', $type)->orWhereNull('business_type')));
        $expiredBatchUnits = ProductBatch::where('quantity', '>', 0)
            ->where($batchScope)
            ->whereNotNull('expiry_date')->where('expiry_date', '<', $today)->sum('quantity');
        $nearExpiryBatchUnits = ProductBatch::where('quantity', '>', 0)
            ->where($batchScope)
            ->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $today->copy()->addDays($alertDays)])->sum('quantity');

        $orders = PosOrder::where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'));
        $todaySales = (clone $orders)->where('created_at', '>=', $today)->sum('total');
        $todayOrders = (clone $orders)->where('created_at', '>=', $today)->count();

        $rx = Prescription::query();
        if (Schema::hasColumn('prescriptions', 'business_type')) {
            $rx->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'));
        } else {
            // Pre-migration fallback (only on a DB that predates the additive
            // business_type column): a prescription belongs to a business when
            // ANY of its line items' products belongs to it. `items` is a JSON
            // array of {product_id, ...} — extract the ids and filter by them.
            $ids = Prescription::query()->get(['id', 'items'])->filter(
                fn ($p) => collect($p->items ?? [])->contains(
                    fn ($it) => \App\Models\Product::whereKey($it['product_id'] ?? 0)
                        ->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'))
                        ->exists()
                )
            )->pluck('id');
            $rx->whereIn('id', $ids);
        }
        $todayPrescriptions = (clone $rx)->where('created_at', '>=', $today)->count();
        $pendingPrescriptions = (clone $rx)->whereIn('status', ['awaiting', 'partial'])->count();

        $purchases = Purchase::query();
        if (Schema::hasColumn('purchases', 'business_type')) {
            $purchases->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'));
        }
        $todayPurchases = (clone $purchases)->where('created_at', '>=', $today)->sum('total');

        $customers = Customer::query();
        if (Schema::hasColumn('customers', 'business_type')) {
            $customers->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'));
        }
        $patients = (clone $customers)->count();

        $topSelling = PosOrder::query()
            ->where(fn ($q) => $q->where('business_type', $type)->orWhereNull('business_type'))
            ->where('created_at', '>=', $today->copy()->subDays(30))
            ->with('items.product:id,name')
            ->get()
            ->flatMap->items
            ->groupBy('product_id')
            ->map(fn ($items) => ['name' => $items->first()->product?->name ?? '—', 'qty' => (int) $items->sum('quantity'), 'total' => round((float) $items->sum('line_total'), 2)])
            ->sortByDesc('total')
            ->take(5)
            ->values();

        $recentPrescriptions = (clone $rx)->latest()->take(6)->get(['id', 'patient_name', 'doctor_name', 'status', 'total', 'created_at']);

        return response()->json([
            'success' => true,
            'data' => [
                'kpis' => [
                    'total_medicines' => $total,
                    'active_medicines' => $active,
                    'low_stock' => $lowStock,
                    'out_of_stock' => $outOfStock,
                    'expiring_soon' => $expiringSoon,
                    'expired' => $expired,
                    'expired_batch_units' => (int) $expiredBatchUnits,
                    'near_expiry_batch_units' => (int) $nearExpiryBatchUnits,
                    'today_sales' => round((float) $todaySales, 2),
                    'today_orders' => $todayOrders,
                    'today_prescriptions' => $todayPrescriptions,
                    'pending_prescriptions' => $pendingPrescriptions,
                    'today_purchases' => round((float) $todayPurchases, 2),
                    'patients' => $patients,
                    'controlled' => $controlled,
                ],
                'top_selling' => $topSelling,
                'recent_prescriptions' => $recentPrescriptions,
            ],
        ]);
    }
}
