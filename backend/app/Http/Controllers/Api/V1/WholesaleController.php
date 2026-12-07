<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Route;
use App\Models\Salesman;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
    public const PRICE_LEVELS = ['retail', 'wholesale', 'dealer'];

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
            'commission_percent' => 'nullable|numeric|min:0|max:100',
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
            'commission_percent' => 'sometimes|numeric|min:0|max:100',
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

    // ---- Reports ------------------------------------------------------------

    /**
     * Sales and commission per salesman over a window.
     */
    public function salesmanSales(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $since = now()->subDays($days)->startOfDay();

        $rows = Salesman::where('business_type', Setting::activeBusinessType())
            ->get()
            ->map(function (Salesman $s) use ($since) {
                $sales = PosOrder::whereHas('customer', fn ($q) => $q->where('salesman_id', $s->id))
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

        $rows = Route::where('business_type', Setting::activeBusinessType())
            ->get()
            ->map(function (Route $r) use ($since) {
                $sales = PosOrder::whereHas('customer', fn ($q) => $q->where('route_id', $r->id))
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
}
