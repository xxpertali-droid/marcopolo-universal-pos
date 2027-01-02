<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Route;
use App\Models\Setting;
use App\Models\Territory;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Wholesale distribution network: territories, distributors, vehicles,
 * route plans and customer credit terms.
 */
class WholesaleNetworkController extends Controller
{
    // ---- Territories -------------------------------------------------------

    public function territories()
    {
        $rows = Territory::where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->withCount(['customers', 'salesmen', 'routes'])
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'message' => 'Territories', 'data' => $rows]);
    }

    public function storeTerritory(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:40|unique:territories,code',
            'region' => 'nullable|string|max:120',
            'manager_name' => 'nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $territory = Territory::create($data);

        return response()->json(['success' => true, 'message' => 'Territory created', 'data' => $territory], 201);
    }

    public function updateTerritory(Request $request, Territory $territory)
    {
        $this->assertOwns($territory->business_type);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'code' => ['nullable', 'string', 'max:40', Rule::unique('territories', 'code')->ignore($territory->id)],
            'region' => 'nullable|string|max:120',
            'manager_name' => 'nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
        ]);
        $territory->update($data);

        return response()->json(['success' => true, 'message' => 'Territory updated', 'data' => $territory->fresh()]);
    }

    public function destroyTerritory(Territory $territory)
    {
        $this->assertOwns($territory->business_type);
        if ($territory->customers()->exists() || $territory->salesmen()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete a territory with customers or salesmen.'], 409);
        }
        $territory->delete();

        return response()->json(['success' => true, 'message' => 'Territory deleted']);
    }

    // ---- Distributors ------------------------------------------------------

    public function distributors()
    {
        $rows = Customer::inActiveBusiness()
            ->where('is_distributor', true)
            ->with('salesman:id,name', 'territory:id,name', 'route:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (Customer $c) {
                $orders = PosOrder::where('customer_id', $c->id)->where('status', 'paid');

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'phone' => $c->phone,
                    'email' => $c->email,
                    'price_level' => $c->price_level,
                    'distributor_commission_percent' => (float) $c->distributor_commission_percent,
                    'territory' => $c->territory?->only(['id', 'name']),
                    'salesman' => $c->salesman?->only(['id', 'name']),
                    'route' => $c->route?->only(['id', 'name']),
                    'credit_limit' => $c->effectiveCreditLimit(),
                    'credit_due_days' => (int) $c->credit_due_days,
                    'credit_hold' => (bool) $c->credit_hold,
                    'balance' => round((float) $c->balance, 2),
                    'is_over_credit_limit' => $c->isOverCreditLimit(),
                    'orders_count' => (clone $orders)->count(),
                    'sales_total' => round((float) (clone $orders)->sum('total'), 2),
                ];
            });

        return response()->json(['success' => true, 'message' => 'Distributors', 'data' => $rows]);
    }

    public function storeDistributor(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20|unique:customers,phone',
            'email' => 'nullable|email|max:255|unique:customers,email',
            'address' => 'nullable|string|max:500',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'route_id' => 'nullable|integer|exists:routes,id',
            'distributor_commission_percent' => 'nullable|numeric|min:0|max:100',
            'credit_limit' => 'nullable|numeric|min:0',
            'credit_due_days' => 'nullable|integer|min:0|max:3650',
            'price_level' => ['nullable', Rule::in(['wholesale', 'dealer'])],
            'credit_hold' => 'sometimes|boolean',
        ]);

        $customer = Customer::create([
            ...$data,
            'price_level' => $data['price_level'] ?? 'dealer',
            'is_distributor' => true,
            'business_type' => Setting::activeBusinessType(),
        ]);

        return response()->json(['success' => true, 'message' => 'Distributor created', 'data' => $customer], 201);
    }

    public function updateDistributor(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => ['nullable', 'string', 'max:20', Rule::unique('customers', 'phone')->ignore($customer->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($customer->id)],
            'address' => 'nullable|string|max:500',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'route_id' => 'nullable|integer|exists:routes,id',
            'distributor_commission_percent' => 'nullable|numeric|min:0|max:100',
            'credit_limit' => 'nullable|numeric|min:0',
            'credit_due_days' => 'nullable|integer|min:0|max:3650',
            'price_level' => ['nullable', Rule::in(['wholesale', 'dealer'])],
            'credit_hold' => 'sometimes|boolean',
            'is_distributor' => 'sometimes|boolean',
        ]);
        $customer->update($data);

        return response()->json(['success' => true, 'message' => 'Distributor updated', 'data' => $customer->fresh()]);
    }

    // ---- Customer credit terms ---------------------------------------------

    /**
     * Update a customer's credit limit / payment terms / hold flag / pricing
     * classification. Never touches the outstanding balance (that only moves
     * through ledger entries).
     */
    public function updateCredit(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);
        $data = $request->validate([
            'credit_limit' => 'nullable|numeric|min:0',
            'credit_due_days' => 'nullable|integer|min:0|max:3650',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'credit_hold' => 'sometimes|boolean',
            'price_level' => ['sometimes', Rule::in(['retail', 'wholesale', 'dealer'])],
            'is_distributor' => 'sometimes|boolean',
            'distributor_commission_percent' => 'nullable|numeric|min:0|max:100',
            'territory_id' => 'nullable|integer|exists:territories,id',
            'salesman_id' => 'nullable|integer|exists:salesmen,id',
            'route_id' => 'nullable|integer|exists:routes,id',
        ]);

        if (array_key_exists('payment_terms_days', $data) && $data['payment_terms_days'] !== null) {
            $data['credit_due_days'] = $data['payment_terms_days'];
        }
        unset($data['payment_terms_days']);

        $customer->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Credit terms updated',
            'data' => [
                'id' => $customer->id,
                'credit_limit' => $customer->effectiveCreditLimit(),
                'credit_due_days' => (int) $customer->credit_due_days,
                'credit_hold' => (bool) $customer->credit_hold,
                'balance' => (float) $customer->balance,
                'is_over_credit_limit' => $customer->isOverCreditLimit(),
            ],
        ]);
    }

    // ---- Vehicles ----------------------------------------------------------

    public function vehicles()
    {
        $rows = Vehicle::with('route:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'message' => 'Vehicles', 'data' => $rows]);
    }

    public function storeVehicle(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'plate_number' => 'nullable|string|max:40|unique:vehicles,plate_number',
            'type' => 'nullable|string|max:40',
            'capacity_kg' => 'nullable|numeric|min:0',
            'driver_name' => 'nullable|string|max:120',
            'driver_phone' => 'nullable|string|max:30',
            'route_id' => 'nullable|integer|exists:routes,id',
            'is_active' => 'sometimes|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $vehicle = Vehicle::create($data);

        return response()->json(['success' => true, 'message' => 'Vehicle created', 'data' => $vehicle], 201);
    }

    public function updateVehicle(Request $request, Vehicle $vehicle)
    {
        $this->assertOwns($vehicle->business_type);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'plate_number' => ['nullable', 'string', 'max:40', Rule::unique('vehicles', 'plate_number')->ignore($vehicle->id)],
            'type' => 'nullable|string|max:40',
            'capacity_kg' => 'nullable|numeric|min:0',
            'driver_name' => 'nullable|string|max:120',
            'driver_phone' => 'nullable|string|max:30',
            'route_id' => 'nullable|integer|exists:routes,id',
            'is_active' => 'sometimes|boolean',
        ]);
        $vehicle->update($data);

        return response()->json(['success' => true, 'message' => 'Vehicle updated', 'data' => $vehicle->fresh()]);
    }

    public function destroyVehicle(Vehicle $vehicle)
    {
        $this->assertOwns($vehicle->business_type);
        $vehicle->delete();

        return response()->json(['success' => true, 'message' => 'Vehicle deleted']);
    }

    // ---- Route planning ----------------------------------------------------

    /**
     * Routes with their territory, vehicle, weekday, salesmen and customer
     * stops — the input for a daily delivery/visit plan.
     */
    public function routePlans(Request $request)
    {
        $day = $request->filled('day') ? strtolower($request->string('day')) : null;

        $rows = Route::where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->with(['territory:id,name', 'vehicle:id,name,plate_number,driver_name,driver_phone'])
            ->when($day, fn ($q) => $q->where(fn ($w) => $w->whereNull('day_of_week')->orWhere('day_of_week', $day)))
            ->orderBy('name')
            ->get()
            ->map(function (Route $route) {
                $customers = Customer::inActiveBusiness()
                    ->where('route_id', $route->id)
                    ->orderBy('name')
                    ->get(['id', 'name', 'phone', 'address', 'balance', 'territory_id', 'salesman_id']);

                return [
                    'id' => $route->id,
                    'name' => $route->name,
                    'day_of_week' => $route->day_of_week,
                    'territory' => $route->territory?->only(['id', 'name']),
                    'vehicle' => $route->vehicle?->only(['id', 'name', 'plate_number', 'driver_name', 'driver_phone']),
                    'stops_count' => $customers->count(),
                    'customers' => $customers,
                ];
            });

        return response()->json(['success' => true, 'message' => 'Route plans', 'data' => $rows]);
    }

    private function assertOwns(?string $businessType): void
    {
        if ($businessType && $businessType !== Setting::activeBusinessType()) {
            abort(403, 'This record belongs to another business type.');
        }
    }
}
