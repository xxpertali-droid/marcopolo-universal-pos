<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\DeviceModel;
use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductVariant;
use App\Models\ServiceCenter;
use App\Models\Setting;
use App\Models\Technician;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Electronics catalogue: device models (brand → model → specs), service centres,
 * technicians, product bundles and the RAM / storage / colour variant listing.
 *
 * Catalogue data (models, centres, technicians) is shared like brands; bundles
 * and variants are scoped to the active business vertical.
 */
class ElectronicsCatalogController extends Controller
{
    use GuardsBusinessType;

    // ---- Device models / specs ---------------------------------------------

    public function deviceModels(Request $request)
    {
        $query = DeviceModel::with('brand:id,name')->withCount('serials');

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('model_number', 'like', "%{$term}%")
                  ->orWhereHas('brand', fn ($b) => $b->where('name', 'like', "%{$term}%"));
            });
        }
        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }
        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->input('brand_id'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Device models retrieved',
            'data' => $query->orderBy('name')->limit(500)->get(),
        ]);
    }

    public function storeDeviceModel(Request $request)
    {
        $data = $request->validate([
            'brand_id' => 'nullable|integer|exists:brands,id',
            'name' => ['required', 'string', 'max:150', Rule::unique('device_models', 'name')->where(fn ($q) => $q->where('brand_id', $request->input('brand_id')))],
            'model_number' => 'nullable|string|max:80',
            'category' => 'nullable|string|max:60',
            'specs' => 'nullable|array',
            'release_year' => 'nullable|integer|min:1990|max:2100',
            'is_active' => 'sometimes|boolean',
        ]);

        $model = DeviceModel::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Device model created',
            'data' => $model->load('brand:id,name'),
        ], 201);
    }

    public function updateDeviceModel(Request $request, DeviceModel $deviceModel)
    {
        $data = $request->validate([
            'brand_id' => 'nullable|integer|exists:brands,id',
            'name' => ['required', 'string', 'max:150', Rule::unique('device_models', 'name')
                ->where(fn ($q) => $q->where('brand_id', $request->input('brand_id', $deviceModel->brand_id)))
                ->ignore($deviceModel->id)],
            'model_number' => 'nullable|string|max:80',
            'category' => 'nullable|string|max:60',
            'specs' => 'nullable|array',
            'release_year' => 'nullable|integer|min:1990|max:2100',
            'is_active' => 'sometimes|boolean',
        ]);

        $deviceModel->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Device model updated',
            'data' => $deviceModel->fresh('brand:id,name'),
        ]);
    }

    public function destroyDeviceModel(DeviceModel $deviceModel)
    {
        if ($deviceModel->serials()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a model that has registered devices.',
            ], 409);
        }
        $deviceModel->delete();

        return response()->json(['success' => true, 'message' => 'Device model deleted']);
    }

    // ---- Service centres ----------------------------------------------------

    public function serviceCenters(Request $request)
    {
        $query = ServiceCenter::withCount(['technicians', 'repairs'])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('phone', 'like', "%{$term}%")
                  ->orWhere('contact_person', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Service centers retrieved',
            'data' => $query->orderBy('name')->get(),
        ]);
    }

    public function storeServiceCenter(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:300',
            'is_authorized' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $center = ServiceCenter::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Service center created',
            'data' => $center,
        ], 201);
    }

    public function updateServiceCenter(Request $request, ServiceCenter $serviceCenter)
    {
        $this->assertInActiveBusiness($serviceCenter);
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:300',
            'is_authorized' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $serviceCenter->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Service center updated',
            'data' => $serviceCenter->fresh(),
        ]);
    }

    public function destroyServiceCenter(ServiceCenter $serviceCenter)
    {
        $this->assertInActiveBusiness($serviceCenter);
        if ($serviceCenter->repairs()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a service center with repair tickets.',
            ], 409);
        }
        $serviceCenter->technicians()->update(['service_center_id' => null]);
        $serviceCenter->delete();

        return response()->json(['success' => true, 'message' => 'Service center deleted']);
    }

    // ---- Technicians --------------------------------------------------------

    public function technicians(Request $request)
    {
        $query = Technician::with('serviceCenter:id,name')
            ->withCount('repairs')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('specialization', 'like', "%{$term}%")
                  ->orWhere('phone', 'like', "%{$term}%");
            });
        }
        if ($request->filled('service_center_id')) {
            $query->where('service_center_id', $request->input('service_center_id'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Technicians retrieved',
            'data' => $query->orderBy('name')->get(),
        ]);
    }

    public function storeTechnician(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'specialization' => 'nullable|string|max:150',
            'service_center_id' => 'nullable|integer|exists:service_centers,id',
            'is_active' => 'sometimes|boolean',
        ]);

        $tech = Technician::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Technician created',
            'data' => $tech->load('serviceCenter:id,name'),
        ], 201);
    }

    public function updateTechnician(Request $request, Technician $technician)
    {
        $this->assertInActiveBusiness($technician);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'specialization' => 'nullable|string|max:150',
            'service_center_id' => 'nullable|integer|exists:service_centers,id',
            'is_active' => 'sometimes|boolean',
        ]);

        $technician->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Technician updated',
            'data' => $technician->fresh('serviceCenter:id,name'),
        ]);
    }

    public function destroyTechnician(Technician $technician)
    {
        $this->assertInActiveBusiness($technician);
        if ($technician->repairs()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a technician with assigned repair tickets.',
            ], 409);
        }
        $technician->delete();

        return response()->json(['success' => true, 'message' => 'Technician deleted']);
    }

    // ---- Product bundles ----------------------------------------------------

    public function bundles(Request $request)
    {
        $query = ProductBundle::with('items.product:id,name,sku,stock_quantity,selling_price')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Bundles retrieved',
            'data' => $query->latest()->get(),
        ]);
    }

    public function storeBundle(Request $request)
    {
        $data = $this->validateBundle($request);
        $bundle = ProductBundle::create(array_merge($this->bundleFields($data), [
            'business_type' => Setting::activeBusinessType(),
        ]));
        $this->syncBundleItems($bundle, $data['items'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Bundle created',
            'data' => $bundle->fresh('items.product:id,name,sku'),
        ], 201);
    }

    public function updateBundle(Request $request, ProductBundle $productBundle)
    {
        $this->assertInActiveBusiness($productBundle);
        $data = $this->validateBundle($request);
        $productBundle->update($this->bundleFields($data));
        if ($request->has('items')) {
            $this->syncBundleItems($productBundle, $data['items'] ?? []);
        }

        return response()->json([
            'success' => true,
            'message' => 'Bundle updated',
            'data' => $productBundle->fresh('items.product:id,name,sku'),
        ]);
    }

    public function destroyBundle(ProductBundle $productBundle)
    {
        $this->assertInActiveBusiness($productBundle);
        $productBundle->items()->delete();
        $productBundle->delete();

        return response()->json(['success' => true, 'message' => 'Bundle deleted']);
    }

    // ---- RAM / storage / colour variants -----------------------------------

    public function variants(Request $request)
    {
        $query = ProductVariant::with('product:id,name,sku,business_type')
            ->whereHas('product', Setting::activeBusinessScope());

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }
        if ($request->filled('ram')) {
            $query->where('ram', $request->input('ram'));
        }
        if ($request->filled('storage')) {
            $query->where('storage', $request->input('storage'));
        }
        if ($request->filled('color')) {
            $query->where('color', $request->input('color'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('sku', 'like', "%{$term}%")
                  ->orWhere('barcode', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Variants retrieved',
            'data' => $query->orderBy('product_id')->orderBy('name')->limit(500)->get(),
        ]);
    }

    /**
     * Accessories = active-business products tagged with the accessory category
     * (or carrying an accessory SKU prefix), for quick cross-sell management.
     */
    public function accessories(Request $request)
    {
        $query = Product::with('category:id,name', 'brand:id,name')
            ->where('business_type', Setting::activeBusinessType())
            ->where(function ($q) {
                $q->whereHas('category', fn ($c) => $c->where('name', 'like', '%accessor%'))
                  ->orWhereHas('category', fn ($c) => $c->where('name', 'like', '%charger%'))
                  ->orWhereHas('category', fn ($c) => $c->where('name', 'like', '%cable%'))
                  ->orWhereHas('category', fn ($c) => $c->where('name', 'like', '%audio%'))
                  ->orWhereHas('category', fn ($c) => $c->where('name', 'like', '%storage%'));
            });

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where('name', 'like', "%{$term}%");
        }

        return response()->json([
            'success' => true,
            'message' => 'Accessories retrieved',
            'data' => $query->orderBy('name')->limit(300)->get(),
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function validateBundle(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'sku' => 'nullable|string|max:80',
            'price' => 'required|numeric|min:0',
            'description' => 'nullable|string|max:2000',
            'is_active' => 'sometimes|boolean',
            'items' => 'nullable|array',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }

    private function bundleFields(array $data): array
    {
        return [
            'name' => $data['name'],
            'sku' => $data['sku'] ?? null,
            'price' => $data['price'],
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];
    }

    private function syncBundleItems(ProductBundle $bundle, array $items): void
    {
        $bundle->items()->delete();
        foreach ($items as $item) {
            $this->assertProductIdInActiveBusiness((int) $item['product_id']);
            $bundle->items()->create([
                'product_id' => $item['product_id'],
                'quantity' => (int) ($item['quantity'] ?? 1),
                'unit_price' => $item['unit_price'] ?? null,
            ]);
        }
    }
}
