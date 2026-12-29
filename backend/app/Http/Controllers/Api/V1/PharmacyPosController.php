<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pharmacy POS endpoints: medicine search (brand / generic / barcode), the
 * sellable batch picker (FEFO order), and a pre-dispense safety check that the
 * till calls before ringing a sale.
 *
 * The search is business-scoped; the batch picker returns ONLY sellable lots
 * (not recalled, not quarantined, not expired, quantity > 0) in FEFO order so
 * the cashier sees exactly what the server will deduct.
 */
class PharmacyPosController extends Controller
{
    use GuardsBusinessType;

    /**
     * Search medicines by brand name, generic/salt name, strength, SKU or
     * barcode. Returns the product with its sellable FEFO batches.
     */
    public function search(Request $request)
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:120',
            'barcode' => 'nullable|string|max:120',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        $limit = min((int) ($data['limit'] ?? 20), 50);
        $type = Setting::activeBusinessType();

        $query = Product::query()
            ->where(Setting::activeBusinessScope())
            ->where('is_active', true);

        if (! empty($data['barcode'])) {
            $query->where('barcode', $data['barcode']);
        } elseif (! empty($data['q'])) {
            $s = trim($data['q']);
            $query->where(function ($w) use ($s) {
                $w->where('name', 'like', "%{$s}%")
                    ->orWhere('generic_name', 'like', "%{$s}%")
                    ->orWhere('dosage_strength', 'like', "%{$s}%")
                    ->orWhere('medicine_strength', 'like', "%{$s}%")
                    ->orWhere('sku', 'like', "%{$s}%")
                    ->orWhere('barcode', 'like', "%{$s}%")
                    ->orWhereHas('genericMedicine', fn ($g) => $g->where('name', 'like', "%{$s}%"));
            });
        }

        $products = $query->with(['genericMedicine:id,name', 'activeIngredient:id,name', 'dosageForm:id,name'])
            ->orderBy('name')
            ->limit($limit)
            ->get();

        // Attach the sellable FEFO pool (one query for all results).
        $pool = ProductBatch::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('quantity', '>', 0)
            ->whereNull('recalled_at')
            ->whereNull('quarantined_at')
            ->where(fn ($q) => $q
                ->whereNull('expiry_date')
                ->orWhere('expiry_date', '>=', now()->startOfDay()))
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $items = $products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'generic_name' => $p->generic_name,
            'generic' => $p->genericMedicine?->name,
            'active_ingredient' => $p->activeIngredient?->name,
            'dosage_form' => $p->dosageForm?->name,
            'strength' => $p->medicine_strength ?? $p->dosage_strength,
            'manufacturer' => $p->manufacturer,
            'selling_price' => (float) $p->selling_price,
            'prescription_required' => (bool) $p->prescription_required,
            'is_controlled' => (bool) $p->is_controlled,
            'requires_cold_chain' => (bool) $p->requires_cold_chain,
            'stock_quantity' => (float) $p->stock_quantity,
            'sellable_quantity' => round((float) ($pool[$p->id] ?? collect())->sum('quantity'), 3),
            'batches' => ($pool[$p->id] ?? collect())->map(fn (ProductBatch $b) => [
                'id' => $b->id,
                'batch_number' => $b->batch_number,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'quantity' => (float) $b->quantity,
                'selling_price' => $b->selling_price !== null ? (float) $b->selling_price : (float) $p->selling_price,
            ])->values(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Medicines retrieved',
            'data' => $items,
        ]);
    }

    /**
     * The sellable FEFO batch list for one medicine (used by the batch picker).
     */
    public function batches(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $batches = ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->whereNull('recalled_at')
            ->whereNull('quarantined_at')
            ->where(fn ($q) => $q
                ->whereNull('expiry_date')
                ->orWhere('expiry_date', '>=', now()->startOfDay()))
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Sellable batches retrieved',
            'data' => $batches->map(fn (ProductBatch $b) => [
                'id' => $b->id,
                'batch_number' => $b->batch_number,
                'manufacturing_date' => $b->manufacturing_date?->toDateString(),
                'expiry_date' => $b->expiry_date?->toDateString(),
                'quantity' => (float) $b->quantity,
                'selling_price' => $b->selling_price !== null ? (float) $b->selling_price : (float) $product->selling_price,
                'storage_requirement' => $b->storage_requirement,
                'requires_cold_chain' => (bool) $b->requires_cold_chain,
            ]),
        ]);
    }

    /**
     * Pre-dispense safety check for a cart: validates the prescription, the
     * pharmacist authorisation, and returns interaction warnings + alternatives.
     * This is a READ-ONLY advisory check — the authoritative enforcement runs
     * inside the sale transaction (OrderController::createSale).
     */
    public function dispenseCheck(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'prescription_id' => 'nullable|integer|exists:prescriptions,id',
        ]);

        $pharmacy = app(\App\Services\Pharmacy\PharmacyGuard::class);

        $products = Product::whereIn('id', collect($data['items'])->pluck('product_id'))->get()
            ->filter(fn (Product $p) => $this->belongsToActiveBusiness($p->business_type))
            ->values()->all();

        $prescription = null;
        if (! empty($data['prescription_id'])) {
            $prescription = \App\Models\Prescription::find($data['prescription_id']);
            if ($prescription && ! $this->prescriptionBelongsToActiveBusiness($prescription)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This prescription belongs to another business type.',
                ], 422);
            }
        }

        $errors = array_merge(
            $pharmacy->validatePrescription($prescription, $products),
            $pharmacy->validatePrescriptionCoverage($prescription, $products)
        );

        if ($pharmacy::requiresPharmacist() && ! $pharmacy::userIsPharmacist($request->user())) {
            $errors[] = 'A pharmacist must authorise this sale.';
        }

        $alternatives = [];
        foreach ($products as $p) {
            if ($p->prescription_required || $p->is_controlled || ! $p->is_active) {
                $alternatives[$p->id] = $pharmacy->alternativesFor($p)->map(fn (Product $alt) => [
                    'id' => $alt->id,
                    'name' => $alt->name,
                    'generic_name' => $alt->generic_name,
                    'strength' => $alt->medicine_strength ?? $alt->dosage_strength,
                    'selling_price' => (float) $alt->selling_price,
                    'stock_quantity' => (float) $alt->stock_quantity,
                ])->values();
            }
        }

        return response()->json([
            'success' => true,
            'message' => empty($errors) ? 'Ready to dispense' : 'Dispense blocked by safety rules',
            'data' => [
                'can_dispense' => empty($errors),
                'errors' => $errors,
                'interaction_warnings' => $pharmacy->interactionWarnings($products),
                'alternatives' => $alternatives,
                'requires_pharmacist' => $pharmacy::requiresPharmacist(),
                'blocks_expired_sales' => $pharmacy::blocksExpiredSales(),
            ],
        ]);
    }
}
