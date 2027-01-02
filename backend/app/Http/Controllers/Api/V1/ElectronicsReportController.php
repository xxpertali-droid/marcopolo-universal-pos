<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\DeviceLifecycleEvent;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\ProductSerial;
use App\Models\RepairJob;
use App\Models\RmaRequest;
use App\Models\Setting;
use App\Models\TradeIn;
use App\Models\WarrantyClaim;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Electronics reporting: device sales, IMEI history, warranty claims, repair
 * revenue & performance, technician performance, used-device inventory,
 * trade-in profitability, product margins and supplier warranty.
 */
class ElectronicsReportController extends Controller
{
    use GuardsBusinessType;

    public function deviceSales(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('pos_order_items as i')
            ->join('pos_orders as o', 'o.id', '=', 'i.pos_order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where(fn ($q) => $q->where('p.business_type', $type)->orWhereNull('p.business_type'))
            ->whereBetween('o.created_at', [$from, $to])
            ->where('o.status', '!=', 'refunded')
            ->where('i.is_cancelled', false)
            ->selectRaw('i.product_id, p.name as product_name, p.sku, c.name as category,
                SUM(i.quantity) as quantity, SUM(i.line_total) as revenue,
                SUM(i.quantity * p.purchase_price) as cost')
            ->groupBy('i.product_id', 'p.name', 'p.sku', 'c.name')
            ->orderByDesc('revenue')
            ->limit(100)
            ->get();

        $items = $rows->map(function ($r) {
            $margin = round((float) $r->revenue - (float) $r->cost, 2);

            return [
                'product_id' => $r->product_id,
                'product_name' => $r->product_name,
                'sku' => $r->sku,
                'category' => $r->category,
                'quantity' => (float) $r->quantity,
                'revenue' => round((float) $r->revenue, 2),
                'cost' => round((float) $r->cost, 2),
                'margin' => $margin,
                'margin_percent' => (float) $r->revenue > 0 ? round(($margin / (float) $r->revenue) * 100, 2) : 0,
            ];
        })->values();

        $serialsSold = ProductSerial::where('status', ProductSerial::SOLD)
            ->whereHas('product', Setting::activeBusinessScope())
            ->whereHas('posOrderItem.order', fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->count();

        return response()->json([
            'success' => true,
            'message' => 'Device sales report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'lines' => $items->count(),
                    'quantity' => round($items->sum('quantity'), 2),
                    'revenue' => round($items->sum('revenue'), 2),
                    'cost' => round($items->sum('cost'), 2),
                    'margin' => round($items->sum('margin'), 2),
                    'serialized_units_sold' => $serialsSold,
                ],
                'rows' => $items,
            ],
        ]);
    }

    public function imeiHistory(Request $request)
    {
        [$from, $to] = $this->range($request);
        $query = DeviceLifecycleEvent::with('serial:id,serial_number,imei1,imei2,product_id,status,condition')
            ->whereBetween('created_at', [$from, $to]);

        if ($request->filled('event')) {
            $query->where('event', $request->input('event'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->whereHas('serial', function ($s) use ($term) {
                $s->where('serial_number', 'like', "%{$term}%")
                  ->orWhere('imei1', 'like', "%{$term}%")
                  ->orWhere('imei2', 'like', "%{$term}%");
            });
        }

        $rows = $query->latest()->limit(500)->get()->map(fn ($e) => [
            'id' => $e->id,
            'serial_id' => $e->serial_id,
            'serial_number' => $e->serial?->serial_number,
            'imei1' => $e->serial?->imei1,
            'imei2' => $e->serial?->imei2,
            'event' => $e->event,
            'description' => $e->description,
            'metadata' => $e->metadata,
            'created_at' => $e->created_at,
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'IMEI history retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'count' => $rows->count(),
                'rows' => $rows,
            ],
        ]);
    }

    public function warrantyClaims(Request $request)
    {
        [$from, $to] = $this->range($request);
        $query = WarrantyClaim::with('product:id,name', 'serial:id,serial_number,imei1,imei2')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->whereBetween('created_at', [$from, $to]);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $claims = $query->get();
        $byStatus = $claims->groupBy('status')->map(fn ($g, $status) => [
            'status' => $status,
            'count' => $g->count(),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Warranty claims report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'claims' => $claims->count(),
                    'open' => $claims->where('status', WarrantyClaim::OPEN)->count(),
                    'approved' => $claims->whereIn('status', [WarrantyClaim::APPROVED, WarrantyClaim::IN_REPAIR, WarrantyClaim::RESOLVED, WarrantyClaim::CLOSED])->count(),
                    'rejected' => $claims->where('status', WarrantyClaim::REJECTED)->count(),
                    'resolved' => $claims->whereIn('status', [WarrantyClaim::RESOLVED, WarrantyClaim::CLOSED])->count(),
                ],
                'by_status' => $byStatus,
                'rows' => $claims->map(fn ($c) => [
                    'id' => $c->id,
                    'claim_number' => $c->claim_number,
                    'customer_name' => $c->customer_name,
                    'product' => $c->product?->name,
                    'serial_number' => $c->serial?->serial_number,
                    'imei1' => $c->serial?->imei1,
                    'issue' => $c->issue,
                    'status' => $c->status,
                    'claim_date' => $c->claim_date?->toDateString(),
                    'resolved_at' => $c->resolved_at?->toDateTimeString(),
                ])->values(),
            ],
        ]);
    }

    public function repairRevenue(Request $request)
    {
        [$from, $to] = $this->range($request);
        $jobs = RepairJob::where(function ($q) {
            $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
        })->whereBetween('created_at', [$from, $to])->get();

        $delivered = $jobs->where('status', RepairJob::DELIVERED);
        $labour = round($delivered->sum('labour_charges'), 2);
        $parts = round($delivered->sum('parts_cost'), 2);
        $other = round($delivered->sum('other_charges'), 2);
        $total = round($labour + $parts + $other, 2);

        return response()->json([
            'success' => true,
            'message' => 'Repair revenue report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'jobs' => $jobs->count(),
                    'delivered' => $delivered->count(),
                    'labour_revenue' => $labour,
                    'parts_revenue' => $parts,
                    'other_revenue' => $other,
                    'total_revenue' => $total,
                    'average_ticket' => $delivered->count() > 0 ? round($total / $delivered->count(), 2) : 0,
                ],
                'by_status' => $jobs->groupBy('status')->map(fn ($g, $status) => [
                    'status' => $status,
                    'count' => $g->count(),
                    'revenue' => round($g->sum(fn ($j) => $j->totalCharges()), 2),
                ])->values(),
            ],
        ]);
    }

    public function repairPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);
        $jobs = RepairJob::with('technician:id,name', 'serviceCenter:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })->whereBetween('created_at', [$from, $to])->get();

        $delivered = $jobs->filter(fn ($j) => $j->status === RepairJob::DELIVERED && $j->received_at && $j->delivered_at);
        $avgHours = $delivered->count() > 0
            ? round($delivered->avg(fn ($j) => $j->received_at->diffInHours($j->delivered_at)), 2)
            : 0;

        return response()->json([
            'success' => true,
            'message' => 'Repair performance report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'jobs' => $jobs->count(),
                    'delivered' => $jobs->where('status', RepairJob::DELIVERED)->count(),
                    'cancelled' => $jobs->where('status', RepairJob::CANCELLED)->count(),
                    'in_progress' => $jobs->whereIn('status', [RepairJob::RECEIVED, RepairJob::DIAGNOSED, RepairJob::IN_PROGRESS, RepairJob::READY])->count(),
                    'avg_turnaround_hours' => $avgHours,
                    'approved' => $jobs->where('approval_status', RepairJob::APPROVAL_APPROVED)->count(),
                    'rejected' => $jobs->where('approval_status', RepairJob::APPROVAL_REJECTED)->count(),
                ],
                'by_status' => $jobs->groupBy('status')->map(fn ($g, $status) => [
                    'status' => $status,
                    'count' => $g->count(),
                ])->values(),
                'by_priority' => $jobs->groupBy(fn ($j) => $j->priority ?: 'normal')->map(fn ($g, $priority) => [
                    'priority' => $priority,
                    'count' => $g->count(),
                ])->values(),
            ],
        ]);
    }

    public function technicianPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);
        $jobs = RepairJob::with('technician:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })->whereBetween('created_at', [$from, $to])->get();

        $groups = $jobs->groupBy(fn ($j) => $j->technician_id ?: ($j->technician ?: 'unassigned'));

        $rows = $groups->map(function ($group, $key) {
            $delivered = $group->where('status', RepairJob::DELIVERED);
            $withTimes = $delivered->filter(fn ($j) => $j->received_at && $j->delivered_at);
            $revenue = round($delivered->sum(fn ($j) => $j->totalCharges()), 2);

            return [
                'technician_id' => $group->first()->technician_id,
                'technician' => $group->first()->technician?->name ?? (is_string($key) ? $key : 'unassigned'),
                'jobs' => $group->count(),
                'delivered' => $delivered->count(),
                'in_progress' => $group->whereIn('status', [RepairJob::RECEIVED, RepairJob::DIAGNOSED, RepairJob::IN_PROGRESS, RepairJob::READY])->count(),
                'revenue' => $revenue,
                'avg_turnaround_hours' => $withTimes->count() > 0
                    ? round($withTimes->avg(fn ($j) => $j->received_at->diffInHours($j->delivered_at)), 2)
                    : 0,
            ];
        })->values()->sortByDesc('revenue')->values();

        return response()->json([
            'success' => true,
            'message' => 'Technician performance report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
            ],
        ]);
    }

    public function usedDeviceInventory(Request $request)
    {
        $query = ProductSerial::with('product:id,name,sku', 'deviceModel:id,name')
            ->whereHas('product', Setting::activeBusinessScope())
            ->whereIn('condition', [ProductSerial::CONDITION_USED, ProductSerial::CONDITION_REFURBISHED])
            ->whereIn('status', [ProductSerial::IN_STOCK, ProductSerial::RETURNED]);

        if ($request->filled('condition')) {
            $query->where('condition', $request->input('condition'));
        }

        $rows = $query->orderByDesc('created_at')->limit(300)->get();

        return response()->json([
            'success' => true,
            'message' => 'Used device inventory retrieved',
            'data' => [
                'totals' => [
                    'units' => $rows->count(),
                    'used' => $rows->where('condition', ProductSerial::CONDITION_USED)->count(),
                    'refurbished' => $rows->where('condition', ProductSerial::CONDITION_REFURBISHED)->count(),
                    'cost_value' => round($rows->sum(fn ($s) => (float) ($s->cost_price ?? 0)), 2),
                ],
                'rows' => $rows->map(fn ($s) => [
                    'id' => $s->id,
                    'serial_number' => $s->serial_number,
                    'imei1' => $s->imei1,
                    'product' => $s->product?->name,
                    'condition' => $s->condition,
                    'grade' => $s->grade,
                    'status' => $s->status,
                    'cost_price' => (float) ($s->cost_price ?? 0),
                    'acquisition_type' => $s->acquisition_type,
                    'created_at' => $s->created_at,
                ])->values(),
            ],
        ]);
    }

    public function tradeInProfitability(Request $request)
    {
        [$from, $to] = $this->range($request);
        $trades = TradeIn::with('usedSerial.posOrderItem')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->where('status', TradeIn::COMPLETED)
            ->whereBetween('created_at', [$from, $to])
            ->get();

        $rows = $trades->map(function ($t) {
            $resale = 0.0;
            if ($t->usedSerial && $t->usedSerial->posOrderItem) {
                $resale = (float) $t->usedSerial->posOrderItem->line_total;
            }
            $cost = (float) ($t->cost_value ?? $t->trade_value);
            $profit = round($resale - $cost, 2);

            return [
                'id' => $t->id,
                'trade_number' => $t->trade_number,
                'mode' => $t->mode,
                'customer_name' => $t->customer_name,
                'old_product_name' => $t->old_product_name,
                'device_condition' => $t->device_condition,
                'trade_value' => (float) $t->trade_value,
                'cost_value' => $cost,
                'resale_value' => $resale,
                'profit' => $profit,
                'sold' => $resale > 0,
            ];
        })->values();

        $sold = $rows->where('sold', true);

        return response()->json([
            'success' => true,
            'message' => 'Trade-in profitability report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'trades' => $rows->count(),
                    'sold_units' => $sold->count(),
                    'trade_value' => round($rows->sum('trade_value'), 2),
                    'cost_value' => round($rows->sum('cost_value'), 2),
                    'resale_value' => round($sold->sum('resale_value'), 2),
                    'realized_profit' => round($sold->sum('profit'), 2),
                ],
                'rows' => $rows,
            ],
        ]);
    }

    public function productMargins(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = Setting::activeBusinessType();

        $rows = DB::table('pos_order_items as i')
            ->join('pos_orders as o', 'o.id', '=', 'i.pos_order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where(fn ($q) => $q->where('p.business_type', $type)->orWhereNull('p.business_type'))
            ->whereBetween('o.created_at', [$from, $to])
            ->where('o.status', '!=', 'refunded')
            ->where('i.is_cancelled', false)
            ->selectRaw('i.product_id, p.name as product_name, p.sku, p.category_id,
                SUM(i.quantity) as quantity, SUM(i.line_total) as revenue,
                SUM(i.quantity * p.purchase_price) as cost')
            ->groupBy('i.product_id', 'p.name', 'p.sku', 'p.category_id')
            ->orderByDesc('revenue')
            ->limit(200)
            ->get();

        $items = $rows->map(function ($r) {
            $revenue = (float) $r->revenue;
            $cost = (float) $r->cost;
            $margin = round($revenue - $cost, 2);

            return [
                'product_id' => $r->product_id,
                'product_name' => $r->product_name,
                'sku' => $r->sku,
                'quantity' => (float) $r->quantity,
                'revenue' => round($revenue, 2),
                'cost' => round($cost, 2),
                'margin' => $margin,
                'margin_percent' => $revenue > 0 ? round(($margin / $revenue) * 100, 2) : 0,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Product margins report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'revenue' => round($items->sum('revenue'), 2),
                    'cost' => round($items->sum('cost'), 2),
                    'margin' => round($items->sum('margin'), 2),
                    'margin_percent' => $items->sum('revenue') > 0
                        ? round(($items->sum('margin') / $items->sum('revenue')) * 100, 2)
                        : 0,
                ],
                'rows' => $items,
            ],
        ]);
    }

    public function supplierWarranty(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $to = now()->addDays($days)->endOfDay()->toDateString();

        $rows = ProductSerial::with('product:id,name,sku', 'supplier:id,name')
            ->whereHas('product', Setting::activeBusinessScope())
            ->whereNotNull('supplier_warranty_end')
            ->where('supplier_warranty_end', '<=', $to)
            ->orderBy('supplier_warranty_end')
            ->limit(300)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Supplier warranty report retrieved',
            'data' => [
                'days' => $days,
                'count' => $rows->count(),
                'items' => $rows->map(fn ($s) => [
                    'id' => $s->id,
                    'serial_number' => $s->serial_number,
                    'imei1' => $s->imei1,
                    'product' => $s->product?->name,
                    'supplier' => $s->supplier?->name,
                    'supplier_warranty_months' => $s->supplier_warranty_months,
                    'supplier_warranty_end' => $s->supplier_warranty_end?->toDateString(),
                    'expired' => $s->supplier_warranty_end?->isPast() ?? false,
                ])->values(),
            ],
        ]);
    }

    /**
     * RMA summary: open / resolved counts and claim-type mix.
     */
    public function rmaSummary(Request $request)
    {
        [$from, $to] = $this->range($request);
        $rmas = RmaRequest::where(function ($q) {
            $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
        })->whereBetween('created_at', [$from, $to])->get();

        return response()->json([
            'success' => true,
            'message' => 'RMA summary retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'rmas' => $rmas->count(),
                    'open' => $rmas->whereIn('status', [RmaRequest::PENDING, RmaRequest::SENT])->count(),
                    'resolved' => $rmas->whereIn('status', [RmaRequest::REPLACEMENT_RECEIVED, RmaRequest::CREDITED, RmaRequest::CLOSED])->count(),
                    'rejected' => $rmas->where('status', RmaRequest::REJECTED)->count(),
                ],
                'by_status' => $rmas->groupBy('status')->map(fn ($g, $status) => ['status' => $status, 'count' => $g->count()])->values(),
                'by_claim_type' => $rmas->groupBy('claim_type')->map(fn ($g, $type) => ['claim_type' => $type, 'count' => $g->count()])->values(),
            ],
        ]);
    }

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }
}
