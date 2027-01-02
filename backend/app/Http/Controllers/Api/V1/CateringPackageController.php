<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringPackage;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Catering package builder — reusable per-head / flat-price packages with a
 * dish list. A package can be applied to an event in one click, stamping its
 * pricing model and menu while keeping the event's own guest count.
 */
class CateringPackageController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringPackage::query()
            ->when(Schema::hasColumn('catering_packages', 'business_type'), fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name');

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function show(CateringPackage $cateringPackage)
    {
        $this->assertInActiveBusiness($cateringPackage);

        return response()->json(['success' => true, 'data' => $cateringPackage]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePackage($request);
        $data['business_type'] = Setting::activeBusinessType();

        $package = CateringPackage::create($data);

        return response()->json(['success' => true, 'message' => 'Package created', 'data' => $package], 201);
    }

    public function update(Request $request, CateringPackage $cateringPackage)
    {
        $this->assertInActiveBusiness($cateringPackage);

        $cateringPackage->update($this->validatePackage($request, true));

        return response()->json(['success' => true, 'message' => 'Package updated', 'data' => $cateringPackage->fresh()]);
    }

    public function destroy(CateringPackage $cateringPackage)
    {
        $this->assertInActiveBusiness($cateringPackage);

        $cateringPackage->delete();

        return response()->json(['success' => true, 'message' => 'Package removed']);
    }

    /**
     * Apply a package to an event: stamps the pricing model and (optionally)
     * replaces the menu with the package's dishes.
     */
    public function apply(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $request->validate([
            'package_id' => 'required|integer|exists:catering_packages,id',
            'replace_menu' => 'nullable|boolean',
        ]);

        $package = CateringPackage::findOrFail($data['package_id']);
        $this->assertInActiveBusiness($package);

        $guests = (int) $cateringEvent->guests;
        if ((int) $package->min_guests > 0 && $guests > 0 && $guests < (int) $package->min_guests) {
            throw ValidationException::withMessages([
                'package_id' => "This package requires at least {$package->min_guests} guests.",
            ]);
        }

        $update = [
            'package_id' => $package->id,
            'pricing_mode' => $package->pricing_mode,
            'per_head_rate' => $package->per_head_rate,
            'package_price' => $package->package_price,
        ];

        if ($request->boolean('replace_menu', true) && ! empty($package->items)) {
            $ids = array_values(array_filter(array_map(fn ($i) => $i['product_id'] ?? null, (array) $package->items)));
            $names = Product::whereIn('id', $ids)->pluck('name', 'id');
            $update['menu'] = array_map(fn ($i) => [
                'product_id' => (int) $i['product_id'],
                'quantity' => (int) ($i['quantity'] ?? 1),
                'unit_price' => $i['unit_price'] ?? null,
                'name' => $names[$i['product_id']] ?? "Product #{$i['product_id']}",
            ], (array) $package->items);
        }

        $cateringEvent->update($update);
        $cateringEvent->refresh();

        // Recompute the total from the package pricing model.
        $cateringEvent->update(['total' => $cateringEvent->computedTotal()]);

        app(\App\Services\CateringCostingService::class)->snapshot($cateringEvent->fresh(), $request->user()?->id, 'Package applied: '.$package->name);

        return response()->json([
            'success' => true,
            'message' => 'Package applied to event',
            'data' => app(CateringEventController::class)->present($cateringEvent->fresh()),
        ]);
    }

    private function validatePackage(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'name' => "{$req}|string|max:150",
            'description' => 'nullable|string|max:500',
            'pricing_mode' => ['nullable', Rule::in(CateringPackage::PRICING_MODES)],
            'per_head_rate' => 'nullable|numeric|min:0',
            'package_price' => 'nullable|numeric|min:0',
            'min_guests' => 'nullable|integer|min:0',
            'items' => 'nullable|array',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }
}
