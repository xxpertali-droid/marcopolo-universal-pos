<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringProductionPlan;
use App\Models\CateringStaffAssignment;
use App\Services\CateringCostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Catering reporting suite: upcoming events, revenue, costing, profitability,
 * guest-based costing, advances, outstanding balances, production consumption,
 * staff performance and delivery performance. Every figure is computed live
 * from the active business's events.
 */
class CateringReportController extends Controller
{
    use GuardsBusinessType;

    public function summary(Request $request)
    {
        $events = CateringEvent::query()
            ->where(\App\Models\Setting::activeBusinessScope())
            ->get();

        $costing = app(CateringCostingService::class);
        $today = now()->toDateString();

        $profitRows = [];
        foreach ($events as $event) {
            $b = $costing->breakdown($event);
            $profitRows[] = [
                'id' => $event->id,
                'title' => $event->title,
                'event_date' => $event->event_date?->toDateString(),
                'status' => $event->status,
                'guests' => (int) $event->guests,
                'total' => (float) $event->total,
                'revenue' => $b['revenue'],
                'total_cost' => $b['total_cost'],
                'profit' => $b['profit'],
                'margin_percent' => $b['margin_percent'],
                'cost_per_guest' => $b['cost_per_guest'],
                'revenue_per_guest' => $b['revenue_per_guest'],
                'categories' => $b['categories'],
            ];
        }

        $upcoming = $events->filter(fn ($e) => $e->event_date && $e->event_date->toDateString() >= $today
            && ! in_array($e->status, ['completed', 'cancelled'], true))
            ->sortBy(fn ($e) => $e->event_date->toDateString())
            ->values()
            ->map(fn ($e) => [
                'id' => $e->id,
                'title' => $e->title,
                'client_name' => $e->client_name,
                'event_date' => $e->event_date?->toDateString(),
                'venue' => $e->venue,
                'guests' => (int) $e->guests,
                'total' => (float) $e->total,
                'advance_paid' => (float) $e->advance_paid,
                'balance' => round(max(0, (float) $e->total - (float) $e->advance_paid), 2),
                'status' => $e->status,
            ]);

        // Revenue (recognised = non-cancelled), refunds and monthly breakdown.
        $recognised = $events->where('status', '!=', 'cancelled');
        $grossRevenue = round((float) $recognised->sum('total'), 2);
        $refundTotal = round((float) $events->sum(fn ($e) => $e->refundTotal()), 2);
        $monthly = $recognised
            ->groupBy(fn ($e) => $e->event_date?->format('Y-m') ?? 'unknown')
            ->map(fn ($group, $month) => ['month' => $month, 'revenue' => round((float) $group->sum('total'), 2), 'events' => $group->count()])
            ->sortKeys()
            ->values();

        $outstandingRows = $events->filter(fn ($e) => ! in_array($e->status, ['cancelled'], true))
            ->map(fn ($e) => [
                'id' => $e->id,
                'title' => $e->title,
                'client_name' => $e->client_name,
                'event_date' => $e->event_date?->toDateString(),
                'total' => (float) $e->total,
                'advance_paid' => (float) $e->advance_paid,
                'balance' => round(max(0, (float) $e->total - (float) $e->advance_paid), 2),
            ])
            ->filter(fn ($r) => $r['balance'] > 0)
            ->sortByDesc('balance')
            ->values();

        $advanceRows = $events->map(fn ($e) => [
            'id' => $e->id,
            'title' => $e->title,
            'event_date' => $e->event_date?->toDateString(),
            'advance_paid' => (float) $e->advance_paid,
            'total' => (float) $e->total,
        ])->sortByDesc('advance_paid')->values();

        // Production consumption aggregated by product/name.
        $consumption = DB::table('catering_consumptions')
            ->whereIn('catering_event_id', $events->pluck('id'))
            ->selectRaw('name, unit, SUM(planned_qty) as planned_qty, SUM(consumed_qty) as consumed_qty, SUM(total_cost) as total_cost')
            ->groupBy('name', 'unit')
            ->get()
            ->map(fn ($r) => [
                'name' => $r->name,
                'unit' => $r->unit,
                'planned_qty' => (float) $r->planned_qty,
                'consumed_qty' => (float) $r->consumed_qty,
                'variance' => round((float) $r->consumed_qty - (float) $r->planned_qty, 3),
                'total_cost' => round((float) $r->total_cost, 2),
            ])->values();

        // Staff performance grouped by staff + role.
        $staff = CateringStaffAssignment::query()
            ->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()))
            ->with('staff:id,name')
            ->get()
            ->groupBy(fn ($s) => ($s->user_id ?? 'role').':'.$s->staff_role)
            ->map(fn ($group) => [
                'user_id' => $group->first()->user_id,
                'staff_name' => $group->first()->staff?->name ?? 'Unassigned',
                'staff_role' => $group->first()->staff_role,
                'assignments' => $group->count(),
                'total_charge' => round((float) $group->sum('charge'), 2),
                'total_paid' => round((float) $group->sum('paid'), 2),
                'balance' => round((float) $group->sum('charge') - (float) $group->sum('paid'), 2),
            ])->values();

        // Delivery performance.
        $deliveries = \App\Models\CateringDelivery::query()
            ->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()))
            ->with('event:id,title,event_date')
            ->get()
            ->map(function ($d) {
                $due = $d->scheduled_at ?? $d->event?->event_date;
                $onTime = $d->delivered_at && $due ? $d->delivered_at->lte(\Illuminate\Support\Carbon::parse($due)->endOfDay()) : null;

                return [
                    'event_id' => $d->catering_event_id,
                    'title' => $d->event?->title,
                    'vehicle' => $d->vehicle,
                    'driver_name' => $d->driver_name,
                    'scheduled_at' => $d->scheduled_at?->toISOString(),
                    'delivered_at' => $d->delivered_at?->toISOString(),
                    'on_time' => $onTime,
                    'cost' => (float) $d->cost,
                    'status' => $d->status,
                ];
            })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'upcoming_events' => $upcoming,
                'revenue' => [
                    'gross' => $grossRevenue,
                    'refunds' => $refundTotal,
                    'net' => round($grossRevenue - $refundTotal, 2),
                    'monthly' => $monthly,
                ],
                'costing' => collect($profitRows)->map(fn ($r) => [
                    'id' => $r['id'],
                    'title' => $r['title'],
                    'event_date' => $r['event_date'],
                    'revenue' => $r['revenue'],
                    'total_cost' => $r['total_cost'],
                    'categories' => $r['categories'],
                ])->values(),
                'profitability' => collect($profitRows)->sortByDesc('profit')->values(),
                'guest_based' => collect($profitRows)->map(fn ($r) => [
                    'id' => $r['id'],
                    'title' => $r['title'],
                    'guests' => $r['guests'],
                    'total_cost' => $r['total_cost'],
                    'revenue' => $r['revenue'],
                    'cost_per_guest' => $r['cost_per_guest'],
                    'revenue_per_guest' => $r['revenue_per_guest'],
                ])->values(),
                'advances' => [
                    'total' => round((float) $events->sum('advance_paid'), 2),
                    'events' => $advanceRows,
                ],
                'outstanding' => [
                    'total' => round((float) $outstandingRows->sum('balance'), 2),
                    'events' => $outstandingRows,
                ],
                'production_consumption' => $consumption,
                'staff_performance' => $staff,
                'delivery_performance' => $deliveries,
                'totals' => [
                    'events' => $events->count(),
                    'total_revenue' => $grossRevenue,
                    'total_cost' => round((float) collect($profitRows)->sum('total_cost'), 2),
                    'total_profit' => round((float) collect($profitRows)->sum('profit'), 2),
                ],
            ],
        ]);
    }
}
