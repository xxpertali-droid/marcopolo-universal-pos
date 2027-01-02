<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\DeliveryChallan;
use App\Models\PosOrder;
use App\Models\Route;
use App\Models\Salesman;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Wholesale vertical module (gated by the `wholesale` module flag):
 * price levels (Retail/Wholesale/Dealer), salesman + route masters, cheque
 * management, and salesman / route / cheque-register reports.
 *
 * Price-level billing is applied automatically in OrderController via
 * Customer::priceFor(). Product bulk/carton pricing uses the shared
 * product_units machinery. Customer ledgers and the aging report already exist.
 */
class WholesaleController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public const PRICE_LEVELS = ['retail', 'wholesale', 'dealer', 'distributor'];

    // ---- Price levels -------------------------------------------------------

    public function priceLevels()
    {
        return response()->json([
            'success' => true,
            'message' => 'Price levels',
            'data' => [
                ['code' => 'retail', 'label' => 'Retail'],
                ['code' => 'wholesale', 'label' => 'Wholesale'],
                ['code' => 'dealer', 'label' => 'Dealer'],
                ['code' => 'distributor', 'label' => 'Distributor'],
            ],
        ]);
    }

    // ---- Salesmen -----------------------------------------------------------

    public function salesmen()
    {
        $rows = Salesman::where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderBy('name')->get();

        return response()->json(['success' => true, 'message' => 'Salesmen', 'data' => $rows]);
    }

    public function storeSalesman(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'commission_percent' => 'nullable|numeric|min:0|max:100',
            'monthly_target' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $salesman = Salesman::create($data);

        app(AuditService::class)->log('wholesale.salesman.created', $request->user()->id, ['name' => $salesman->name], 'Salesman created', Salesman::class, $salesman->id);

        return response()->json(['success' => true, 'message' => 'Salesman created', 'data' => $salesman], 201);
    }

    public function updateSalesman(Request $request, Salesman $salesman)
    {
        $this->assertOwnsSalesman($salesman);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'commission_percent' => 'sometimes|numeric|min:0|max:100',
            'monthly_target' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);
        $salesman->update($data);

        return response()->json(['success' => true, 'message' => 'Salesman updated', 'data' => $salesman->fresh()]);
    }

    public function destroySalesman(Salesman $salesman)
    {
        $this->assertOwnsSalesman($salesman);
        if ($salesman->customers()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete a salesman with assigned customers.'], 409);
        }
        $salesman->delete();

        return response()->json(['success' => true, 'message' => 'Salesman deleted']);
    }

    // ---- Routes -------------------------------------------------------------

    public function routes()
    {
        $rows = Route::where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderBy('name')->get();

        return response()->json(['success' => true, 'message' => 'Routes', 'data' => $rows]);
    }

    public function storeRoute(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'day_of_week' => 'nullable|string|max:12',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'is_active' => 'sometimes|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $route = Route::create($data);

        return response()->json(['success' => true, 'message' => 'Route created', 'data' => $route], 201);
    }

    public function updateRoute(Request $request, Route $route)
    {
        $this->assertOwnsRoute($route);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'day_of_week' => 'nullable|string|max:12',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'is_active' => 'sometimes|boolean',
        ]);
        $route->update($data);

        return response()->json(['success' => true, 'message' => 'Route updated', 'data' => $route->fresh()]);
    }

    public function destroyRoute(Route $route)
    {
        $this->assertOwnsRoute($route);
        if ($route->customers()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete a route with assigned customers.'], 409);
        }
        $route->delete();

        return response()->json(['success' => true, 'message' => 'Route deleted']);
    }

    // ---- Cheques ------------------------------------------------------------

    public function cheques(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'cleared', 'bounced', 'cancelled'])],
            'direction' => ['nullable', Rule::in(['received', 'issued'])],
        ]);

        $rows = Cheque::where('business_type', Setting::activeBusinessType())
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['direction'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->orderBy('due_date')
            ->get();

        return response()->json(['success' => true, 'message' => 'Cheques', 'data' => $rows]);
    }

    public function storeCheque(Request $request)
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(['received', 'issued'])],
            'bank' => 'required|string|max:120',
            'number' => 'required|string|max:60',
            'amount' => 'required|numeric|gt:0',
            'cheque_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'status' => ['nullable', Rule::in(['pending', 'cleared', 'bounced', 'cancelled'])],
            'party_name' => 'nullable|string|max:120',
            'reference' => 'nullable|string|max:120',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $data['created_by'] = $request->user()->id;
        $cheque = Cheque::create($data);

        app(AuditService::class)->log('wholesale.cheque.created', $request->user()->id, ['number' => $cheque->number], 'Cheque recorded', Cheque::class, $cheque->id);

        return response()->json(['success' => true, 'message' => 'Cheque recorded', 'data' => $cheque], 201);
    }

    public function updateChequeStatus(Request $request, Cheque $cheque)
    {
        $this->assertOwnsCheque($cheque);
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'cleared', 'bounced', 'cancelled'])],
        ]);
        $cheque->update($data);

        return response()->json(['success' => true, 'message' => 'Cheque updated', 'data' => $cheque->fresh()]);
    }

    public function destroyCheque(Cheque $cheque)
    {
        $this->assertOwnsCheque($cheque);
        $cheque->delete();

        return response()->json(['success' => true, 'message' => 'Cheque deleted']);
    }

    // ---- Bulk actions -------------------------------------------------------

    /**
     * Bulk salesman actions (admin, module-gated). Scoped to the active business.
     * Supported: delete (blocked when a salesman still has assigned customers),
     * activate, deactivate, edit (commission_percent / phone / is_active).
     */
    public function bulkSalesmen(Request $request)
    {
        return $this->bulkAction($request, Salesman::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->customers()->exists()) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'commission_percent' => ['type' => 'number'],
                'phone' => ['type' => 'string'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'salesmen');
    }

    /**
     * Bulk route actions. Supported: delete (blocked when customers are assigned),
     * activate, deactivate, edit (name / is_active).
     */
    public function bulkRoutes(Request $request)
    {
        return $this->bulkAction($request, Route::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->customers()->exists()) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'name' => ['type' => 'string'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'routes');
    }

    /**
     * Bulk cheque actions. Supported: delete, set-status (pending/cleared/
     * bounced/cancelled).
     */
    public function bulkCheques(Request $request)
    {
        return $this->bulkAction($request, Cheque::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'set-status' => function (Collection $rows) use ($request) {
                $data = $request->validate([
                    'status' => ['required', Rule::in(['pending', 'cleared', 'bounced', 'cancelled'])],
                ]);
                $updated = 0;
                foreach ($rows as $row) {
                    $row->update(['status' => $data['status']]);
                    $updated++;
                }

                return ['processed' => $updated];
            },
        ], 'cheques');
    }

    // ---- Reports ------------------------------------------------------------

    /**
     * Sales and commission per salesman over a window.
     */
    public function salesmanSales(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $since = now()->subDays($days)->startOfDay();

        $rows = Salesman::where(Setting::activeBusinessScope())
            ->get()
            ->map(function (Salesman $s) use ($since) {
                $sales = PosOrder::whereHas('customer', fn ($q) => $q->where('salesman_id', $s->id))
                    ->inActiveBusiness()
                    ->where('created_at', '>=', $since)
                    ->where('status', 'paid');
                $total = (float) (clone $sales)->sum('total');
                return [
                    'salesman_id' => $s->id,
                    'name' => $s->name,
                    'orders' => (clone $sales)->count(),
                    'sales_total' => round($total, 2),
                    'commission_percent' => (float) $s->commission_percent,
                    'commission' => round($total * (float) $s->commission_percent / 100, 2),
                ];
            })
            ->filter(fn ($r) => $r['orders'] > 0 || $r['commission'] > 0)
            ->sortByDesc('sales_total')
            ->values();

        return response()->json(['success' => true, 'message' => 'Salesman sales', 'data' => ['days' => $days, 'rows' => $rows]]);
    }

    /**
     * Sales per delivery route over a window.
     */
    public function routeSales(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $since = now()->subDays($days)->startOfDay();

        $rows = Route::where(Setting::activeBusinessScope())
            ->get()
            ->map(function (Route $r) use ($since) {
                $sales = PosOrder::whereHas('customer', fn ($q) => $q->where('route_id', $r->id))
                    ->inActiveBusiness()
                    ->where('created_at', '>=', $since)
                    ->where('status', 'paid');
                return [
                    'route_id' => $r->id,
                    'name' => $r->name,
                    'orders' => (clone $sales)->count(),
                    'sales_total' => round((float) (clone $sales)->sum('total'), 2),
                ];
            })
            ->filter(fn ($r) => $r['orders'] > 0)
            ->sortByDesc('sales_total')
            ->values();

        return response()->json(['success' => true, 'message' => 'Route sales', 'data' => ['days' => $days, 'rows' => $rows]]);
    }

    /**
     * Cheque register (with pending / post-dated reminder context).
     */
    public function chequeRegister(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);

        $rows = Cheque::where('business_type', Setting::activeBusinessType())
            ->orderBy('due_date')
            ->get()
            ->map(fn (Cheque $c) => [
                'id' => $c->id,
                'direction' => $c->direction,
                'bank' => $c->bank,
                'number' => $c->number,
                'amount' => (float) $c->amount,
                'due_date' => $c->due_date?->toDateString(),
                'status' => $c->status,
                'party_name' => $c->party_name,
                'reference' => $c->reference,
                'days_until_due' => $c->due_date ? $c->due_date->startOfDay()->diffInDays(now()->startOfDay(), false) : null,
            ]);

        return response()->json(['success' => true, 'message' => 'Cheque register', 'data' => ['days' => $days, 'rows' => $rows]]);
    }

    /**
     * Cheque reminders: pending cheques split into overdue (due_date in the
     * past), due-soon (within N days, default 7) and upcoming. Direction-aware
     * totals so a distributor knows how much is expected (received) vs payable
     * (issued).
     */
    public function chequeReminders(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 7);
        $today = now()->startOfDay();
        $horizon = $today->copy()->addDays($days);

        $pending = Cheque::where('business_type', Setting::activeBusinessType())
            ->where('status', 'pending')
            ->orderBy('due_date')
            ->get();

        $overdue = $pending->filter(fn ($c) => $c->due_date && $c->due_date->lt($today))->values();
        $dueSoon = $pending->filter(fn ($c) => $c->due_date && $c->due_date->between($today, $horizon))->values();
        $upcoming = $pending->filter(fn ($c) => ! $c->due_date || $c->due_date->gt($horizon))->values();

        $present = fn (Cheque $c) => [
            'id' => $c->id,
            'direction' => $c->direction,
            'bank' => $c->bank,
            'number' => $c->number,
            'amount' => (float) $c->amount,
            'due_date' => $c->due_date?->toDateString(),
            'days_until_due' => $c->due_date ? (int) $today->diffInDays($c->due_date->copy()->startOfDay(), false) : null,
            'party_name' => $c->party_name,
            'reference' => $c->reference,
        ];

        $map = fn ($rows) => $rows->map($present)->values();
        $overdueRows = $map($overdue);
        $dueSoonRows = $map($dueSoon);
        $upcomingRows = $map($upcoming);

        return response()->json([
            'success' => true,
            'message' => 'Cheque reminders',
            'data' => [
                'days' => $days,
                'overdue' => $overdueRows,
                'due_soon' => $dueSoonRows,
                'upcoming' => $upcomingRows,
                'totals' => [
                    'overdue_amount' => round((float) $overdueRows->sum('amount'), 2),
                    'due_soon_amount' => round((float) $dueSoonRows->sum('amount'), 2),
                    'overdue_count' => $overdueRows->count(),
                    'due_soon_count' => $dueSoonRows->count(),
                ],
            ],
        ]);
    }

    // ---- Delivery challans --------------------------------------------------

    /**
     * List delivery challans (filter by status, search by number/customer).
     */
    public function challans(Request $request)
    {
        $query = DeliveryChallan::with('customer:id,name', 'route:id,name', 'salesman:id,name')
            ->where('business_type', Setting::activeBusinessType());

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('challan_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('bilty_number', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Delivery challans retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($c) => $this->presentChallan($c))->values(),
        ]);
    }

    /**
     * Create a delivery challan. Items may be supplied directly or pulled from a
     * linked sale (pos_order_id).
     */
    public function storeChallan(Request $request)
    {
        $data = $request->validate([
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'route_id' => 'nullable|integer|exists:routes,id',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'transport_name' => 'nullable|string|max:120',
            'bilty_number' => 'nullable|string|max:80',
            'vehicle_number' => 'nullable|string|max:40',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.product_name' => 'required|string|max:150',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        // The challan may only reference records owned by the active business.
        if (! empty($data['pos_order_id'])) {
            $posOrder = PosOrder::find($data['pos_order_id']);
            if ($posOrder) {
                $this->assertInActiveBusiness($posOrder);
            }
        }
        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);
        if (! empty($data['route_id'])) {
            $route = Route::find($data['route_id']);
            if ($route) {
                $this->assertInActiveBusiness($route);
            }
        }
        if (! empty($data['salesman_id'])) {
            $salesman = Salesman::find($data['salesman_id']);
            if ($salesman) {
                $this->assertInActiveBusiness($salesman);
            }
        }
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        $challan = DB::transaction(function () use ($data, $request) {
            $challan = DeliveryChallan::create([
                'challan_number' => $this->nextChallanNumber(),
                'pos_order_id' => $data['pos_order_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'] ?? null,
                'route_id' => $data['route_id'] ?? null,
                'salesman_id' => $data['salesman_id'] ?? null,
                'transport_name' => $data['transport_name'] ?? null,
                'bilty_number' => $data['bilty_number'] ?? null,
                'vehicle_number' => $data['vehicle_number'] ?? null,
                'status' => DeliveryChallan::DISPATCHED,
                'dispatched_at' => now(),
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['items'] as $item) {
                $qty = (float) $item['quantity'];
                $price = (float) ($item['unit_price'] ?? 0);
                $challan->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'product_name' => $item['product_name'],
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total' => round($qty * $price, 2),
                ]);
            }
            $challan->recomputeTotals();

            return $challan;
        });

        app(AuditService::class)->log('wholesale.challan.created', $request->user()->id, [
            'challan_number' => $challan->challan_number, 'customer' => $challan->customer_name,
        ], 'Delivery challan issued', DeliveryChallan::class, $challan->id);

        return response()->json([
            'success' => true,
            'message' => 'Delivery challan issued',
            'data' => $this->presentChallan($challan->load('customer:id,name', 'route:id,name', 'salesman:id,name', 'items')),
        ], 201);
    }

    /**
     * Advance a challan through its status flow (dispatch → delivered/returned).
     */
    public function challanStatus(Request $request, DeliveryChallan $challan)
    {
        $this->assertOwnsChallan($challan);
        $data = $request->validate(['status' => ['required', Rule::in(DeliveryChallan::STATUSES)]]);

        $challan->update([
            'status' => $data['status'],
            'delivered_at' => $data['status'] === DeliveryChallan::DELIVERED ? now() : $challan->delivered_at,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Challan status updated',
            'data' => $this->presentChallan($challan->fresh('customer:id,name', 'route:id,name', 'salesman:id,name', 'items')),
        ]);
    }

    // ---- Ownership guards ---------------------------------------------------

    private function assertOwnsSalesman(Salesman $salesman): void
    {
        if ($salesman->business_type && $salesman->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This salesman belongs to another business type.');
        }
    }

    private function assertOwnsRoute(Route $route): void
    {
        if ($route->business_type && $route->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This route belongs to another business type.');
        }
    }

    private function assertOwnsCheque(Cheque $cheque): void
    {
        if ($cheque->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This cheque belongs to another business type.');
        }
    }

    private function assertOwnsChallan(DeliveryChallan $challan): void
    {
        if ($challan->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This challan belongs to another business type.');
        }
    }

    private function nextChallanNumber(): string
    {
        $base = 'CHL-'.now()->format('ymd');
        $n = 0;
        while (DeliveryChallan::where('challan_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function presentChallan(DeliveryChallan $c): array
    {
        return [
            'id' => $c->id,
            'challan_number' => $c->challan_number,
            'customer' => $c->relationLoaded('customer') && $c->customer ? ['id' => $c->customer->id, 'name' => $c->customer->name] : null,
            'customer_name' => $c->customer_name,
            'customer_phone' => $c->customer_phone,
            'route' => $c->relationLoaded('route') && $c->route ? ['id' => $c->route->id, 'name' => $c->route->name] : null,
            'salesman' => $c->relationLoaded('salesman') && $c->salesman ? ['id' => $c->salesman->id, 'name' => $c->salesman->name] : null,
            'transport_name' => $c->transport_name,
            'bilty_number' => $c->bilty_number,
            'vehicle_number' => $c->vehicle_number,
            'total_qty' => (float) $c->total_qty,
            'total_amount' => (float) $c->total_amount,
            'status' => $c->status,
            'dispatched_at' => $c->dispatched_at,
            'delivered_at' => $c->delivered_at,
            'notes' => $c->notes,
            'items' => $c->relationLoaded('items') ? $c->items->map(fn ($i) => [
                'id' => $i->id, 'product_name' => $i->product_name,
                'quantity' => (float) $i->quantity, 'unit_price' => (float) $i->unit_price,
                'total' => (float) $i->total,
            ])->values() : [],
            'created_at' => $c->created_at,
        ];
    }
}
