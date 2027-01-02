<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentBundleItem;
use App\Models\GarmentLookbook;
use App\Models\GarmentLookbookItem;
use App\Models\GarmentLoyaltyTier;
use App\Models\GarmentOutfitBundle;
use App\Models\PosOrder;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Garments merchandising: lookbooks, outfit bundles and the loyalty tier
 * programme.
 */
class GarmentsMerchandisingController extends Controller
{
    use GuardsBusinessType;

    // ---- Lookbooks -----------------------------------------------------------

    public function lookbooks()
    {
        $rows = GarmentLookbook::with('items.product:id,name,sku', 'items.variant:id,name,size,color')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get();

        return response()->json(['success' => true, 'message' => 'Lookbooks retrieved', 'data' => $rows]);
    }

    public function showLookbook(GarmentLookbook $lookbook)
    {
        $this->assertInActiveBusiness($lookbook);
        $lookbook->load('items.product:id,name,sku', 'items.variant:id,name,size,color');

        return response()->json(['success' => true, 'message' => 'Lookbook retrieved', 'data' => $lookbook]);
    }

    public function storeLookbook(Request $request)
    {
        $data = $this->validateLookbook($request);
        $items = $data['items'] ?? [];
        unset($data['items']);
        $data['business_type'] = Setting::activeBusinessType();

        $lookbook = GarmentLookbook::create($data);
        $this->syncLookbookItems($lookbook, $items);

        return response()->json(['success' => true, 'message' => 'Lookbook created', 'data' => $lookbook->load('items')], 201);
    }

    public function updateLookbook(Request $request, GarmentLookbook $lookbook)
    {
        $this->assertInActiveBusiness($lookbook);
        $data = $this->validateLookbook($request, true);
        if (array_key_exists('items', $data)) {
            $this->syncLookbookItems($lookbook, $data['items'] ?? []);
            unset($data['items']);
        }
        $lookbook->update($data);

        return response()->json(['success' => true, 'message' => 'Lookbook updated', 'data' => $lookbook->fresh('items')]);
    }

    public function destroyLookbook(GarmentLookbook $lookbook)
    {
        $this->assertInActiveBusiness($lookbook);
        $lookbook->delete();

        return response()->json(['success' => true, 'message' => 'Lookbook removed']);
    }

    public function addLookbookItem(Request $request, GarmentLookbook $lookbook)
    {
        $this->assertInActiveBusiness($lookbook);
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'variant_id' => 'nullable|integer|exists:product_variants,id',
            'notes' => 'nullable|string|max:255',
            'sort_order' => 'nullable|integer|min:0',
        ]);
        $this->assertProductIdInActiveBusiness((int) $data['product_id']);

        $item = $lookbook->items()->create($data);

        return response()->json(['success' => true, 'message' => 'Lookbook item added', 'data' => $item], 201);
    }

    public function removeLookbookItem(GarmentLookbook $lookbook, GarmentLookbookItem $item)
    {
        $this->assertInActiveBusiness($lookbook);
        if ((int) $item->lookbook_id !== (int) $lookbook->id) {
            abort(404);
        }
        $item->delete();

        return response()->json(['success' => true, 'message' => 'Lookbook item removed']);
    }

    // ---- Outfit bundles ------------------------------------------------------

    public function bundles()
    {
        $rows = GarmentOutfitBundle::with('items.product:id,name,sku,selling_price', 'items.variant:id,name,size,color,price')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get();

        return response()->json(['success' => true, 'message' => 'Outfit bundles retrieved', 'data' => $rows]);
    }

    public function showBundle(GarmentOutfitBundle $bundle)
    {
        $this->assertInActiveBusiness($bundle);
        $bundle->load('items.product:id,name,sku,selling_price', 'items.variant:id,name,size,color,price');

        return response()->json(['success' => true, 'message' => 'Outfit bundle retrieved', 'data' => $bundle]);
    }

    public function storeBundle(Request $request)
    {
        $data = $this->validateBundle($request);
        $items = $data['items'] ?? [];
        unset($data['items']);
        $data['business_type'] = Setting::activeBusinessType();

        $bundle = GarmentOutfitBundle::create($data);
        $this->syncBundleItems($bundle, $items);

        return response()->json(['success' => true, 'message' => 'Outfit bundle created', 'data' => $bundle->load('items')], 201);
    }

    public function updateBundle(Request $request, GarmentOutfitBundle $bundle)
    {
        $this->assertInActiveBusiness($bundle);
        $data = $this->validateBundle($request, true);
        if (array_key_exists('items', $data)) {
            $this->syncBundleItems($bundle, $data['items'] ?? []);
            unset($data['items']);
        }
        $bundle->update($data);

        return response()->json(['success' => true, 'message' => 'Outfit bundle updated', 'data' => $bundle->fresh('items')]);
    }

    public function destroyBundle(GarmentOutfitBundle $bundle)
    {
        $this->assertInActiveBusiness($bundle);
        $bundle->delete();

        return response()->json(['success' => true, 'message' => 'Outfit bundle removed']);
    }

    // ---- Loyalty tiers -------------------------------------------------------

    public function loyaltyTiers()
    {
        $rows = GarmentLoyaltyTier::where(Setting::activeBusinessScope())
            ->orderBy('min_spend')
            ->get();

        return response()->json(['success' => true, 'message' => 'Loyalty tiers retrieved', 'data' => $rows]);
    }

    public function storeLoyaltyTier(Request $request)
    {
        $data = $this->validateTier($request);
        $data['business_type'] = Setting::activeBusinessType();
        $tier = GarmentLoyaltyTier::create($data);

        return response()->json(['success' => true, 'message' => 'Loyalty tier created', 'data' => $tier], 201);
    }

    public function updateLoyaltyTier(Request $request, GarmentLoyaltyTier $loyaltyTier)
    {
        $this->assertInActiveBusiness($loyaltyTier);
        $loyaltyTier->update($this->validateTier($request, true));

        return response()->json(['success' => true, 'message' => 'Loyalty tier updated', 'data' => $loyaltyTier->fresh()]);
    }

    public function destroyLoyaltyTier(GarmentLoyaltyTier $loyaltyTier)
    {
        $this->assertInActiveBusiness($loyaltyTier);
        $loyaltyTier->delete();

        return response()->json(['success' => true, 'message' => 'Loyalty tier removed']);
    }

    /**
     * Resolve a customer's garments loyalty status from their paid spend.
     */
    public function loyaltyStatus(Request $request)
    {
        $data = $request->validate(['customer_id' => 'required|integer|exists:customers,id']);

        $spend = (float) PosOrder::where('customer_id', $data['customer_id'])
            ->where('status', 'paid')
            ->where(Setting::activeBusinessScope())
            ->sum('total');

        $tiers = GarmentLoyaltyTier::where(Setting::activeBusinessScope())
            ->where('is_active', true)
            ->orderByDesc('min_spend')
            ->get();

        $tier = $tiers->first(fn ($t) => $spend >= (float) $t->min_spend);

        return response()->json([
            'success' => true,
            'message' => 'Loyalty status retrieved',
            'data' => [
                'customer_id' => (int) $data['customer_id'],
                'total_spend' => round($spend, 2),
                'tier' => $tier,
                'tiers' => $tiers->values(),
            ],
        ]);
    }

    // ---- Helpers -------------------------------------------------------------

    private function validateLookbook(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'name' => "{$req}|string|max:120",
            'season' => 'nullable|string|max:40',
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'description' => 'nullable|string|max:500',
            'cover_image' => 'nullable|string|max:500',
            'status' => ['nullable', Rule::in(['draft', 'published', 'archived'])],
            'items' => 'nullable|array',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.notes' => 'nullable|string|max:255',
            'items.*.sort_order' => 'nullable|integer|min:0',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        foreach ($data['items'] ?? [] as $item) {
            if (! empty($item['variant_id'])) {
                $this->assertProductVariantInActiveBusiness((int) $item['variant_id']);
            }
        }

        return $data;
    }

    private function syncLookbookItems(GarmentLookbook $lookbook, array $items): void
    {
        $lookbook->items()->delete();
        foreach (array_values($items) as $i => $item) {
            $lookbook->items()->create([
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'notes' => $item['notes'] ?? null,
                'sort_order' => $item['sort_order'] ?? $i,
            ]);
        }
    }

    private function validateBundle(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'name' => "{$req}|string|max:120",
            'sku' => 'nullable|string|max:60',
            'price' => 'nullable|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|lte:90',
            'is_active' => 'nullable|boolean',
            'items' => 'nullable|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'nullable|integer|min:1',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        foreach ($data['items'] ?? [] as $item) {
            if (! empty($item['variant_id'])) {
                $this->assertProductVariantInActiveBusiness((int) $item['variant_id']);
            }
        }

        return $data;
    }

    private function syncBundleItems(GarmentOutfitBundle $bundle, array $items): void
    {
        $bundle->items()->delete();
        foreach ($items as $item) {
            $bundle->items()->create([
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'quantity' => (int) ($item['quantity'] ?? 1),
            ]);
        }
    }

    private function validateTier(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:80",
            'min_spend' => 'nullable|numeric|min:0',
            'points_multiplier' => 'nullable|numeric|min:0|max:100',
            'discount_percent' => 'nullable|numeric|min:0|lte:90',
            'is_active' => 'nullable|boolean',
        ]);
    }
}
