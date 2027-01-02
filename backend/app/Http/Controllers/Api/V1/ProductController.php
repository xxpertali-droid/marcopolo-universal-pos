<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Requests\Api\V1\StoreProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;
    /**
     * CSV column order used by export and expected (in order) by import.
     * Business-specific attribute columns are appended so existing catalog
     * exports still share the same leading columns.
     */
    public const CSV_COLUMNS = [
        'name', 'sku', 'barcode', 'category', 'description', 'emoji',
        'purchase_price', 'selling_price', 'stock_quantity', 'low_stock_threshold',
        'expiry_date', 'is_active',
        'business_type', 'wholesale_price', 'min_order_qty', 'is_weighable',
        'weight_value', 'perishable', 'generic_name', 'dosage_strength', 'is_controlled',
        'discount_percent', 'loyalty_points',
    ];

    /**
     * List products. Returns a plain array unless pagination is requested
     * (via ?page or ?per_page), in which case a paginated envelope is returned.
     * Supports ?category=<slug>, ?q=<search>, ?low=1, ?is_active=0.
     */
    public function index(Request $request)
    {
        $branchId = $request->user()->branch_id;
        // `light=1` is the POS catalog shape: it drops the relations the till
        // never renders (brand, batches, serials — batches/serials are fetched
        // per product by their own endpoints) so a large catalog stays small
        // and fast. The default response is unchanged (full relations) for
        // every other consumer.
        $relations = ['category', 'unit', 'variants', 'branchStock', 'productUnits.unit'];
        if (! $request->boolean('light')) {
            array_push($relations, 'brand', 'batches', 'serials');
        }
        $query = Product::with($relations)
            ->withCount('modifierGroups')
            ->when($request->filled('category'), function ($q) use ($request) {
                $q->whereHas('category', fn ($cq) => $cq->where('slug', $request->string('category')));
            })
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->string('q').'%';
                // Brand-name AND salt/generic-name AND dosage search, so a
                // pharmacist can find a medicine by its brand OR its salt.
                $q->where(fn ($w) => $w
                    ->where('name', 'like', $term)
                    ->orWhere('generic_name', 'like', $term)
                    ->orWhere('dosage_strength', 'like', $term));
            })
            ->when($request->boolean('controlled'), fn ($q) => $q->where('is_controlled', true))
            ->when($request->boolean('low'), fn ($q) => $q->whereColumn('stock_quantity', '<=', 'low_stock_threshold'))
            ->when($request->has('is_active'), function ($q) use ($request) {
                $q->where('is_active', $request->boolean('is_active'));
            })
            // Strict, server-side enforcement: ALWAYS scope to the active business
            // type. A client-supplied `business_type` parameter is ignored, so
            // another business's products can never be reached via the API.
            // Untagged (legacy) products are treated as belonging (safe migration).
            ->where(Setting::activeBusinessScope())
            ->orderBy('name');

        if ($request->has('page') || $request->has('per_page')) {
            $per = min(max((int) $request->input('per_page', 12), 1), 100);
            $paginator = $query->paginate($per)->withQueryString();
            $paginator->getCollection()->each->setSaleBranch($branchId);

            return response()->json([
                'success' => true,
                'message' => 'Products retrieved successfully',
                'data' => [
                    'items' => $paginator->items(),
                    'meta' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                    ],
                ],
            ]);
        }

        $products = $query->get();
        $products->each->setSaleBranch($branchId);

        return response()->json([
            'success' => true,
            'message' => 'Products retrieved successfully',
            'data' => $products,
        ]);
    }

    /**
     * Products at or below their low-stock threshold (for alerts).
     */
    public function lowStock(Request $request)
    {
        $products = Product::with('category')
            ->where('is_active', true)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->where(Setting::activeBusinessScope())
            ->orderBy('stock_quantity')
            ->limit(20)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Low stock products retrieved',
            'data' => $products,
        ]);
    }

    /**
     * Barcode/SKU lookup for the cashier scanner. Exact match on barcode,
     * then SKU, then an exact name match as a convenience fallback.
     */
    public function lookup(Request $request)
    {
        $code = trim((string) $request->input('code'));

        if ($code === '') {
            return response()->json([
                'success' => false,
                'message' => 'A barcode or SKU code is required.',
            ], 422);
        }

        // Weight-embedded scale barcode (e.g. 20 12345 00150 7): resolve the
        // PLU to a product and return the parsed weight for the POS to add.
        $weightInfo = app(\App\Services\Grocery\WeightBarcodeService::class)->parse($code);
        $lookupCode = $code;
        $parsedWeight = null;
        if ($weightInfo['is_weight_barcode'] && $weightInfo['plu']) {
            $lookupCode = $weightInfo['plu'];
            $parsedWeight = [
                'weight' => $weightInfo['weight'],
                'weight_unit' => $weightInfo['weight_unit'],
                'price' => $weightInfo['price'],
                'value_type' => $weightInfo['value_type'],
            ];
        }

        $product = Product::with('category', 'branchStock', 'variants')
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->where('barcode', $lookupCode)
                ->orWhere('sku', $lookupCode)
                ->orWhere('plu', $lookupCode))
            ->where(Setting::activeBusinessScope())
            ->first();

        // Per-variant barcode (garments size × colour matrix): a scanned variant
        // code resolves its parent product and flags which variant was scanned.
        $matchedVariantId = null;
        if (! $product) {
            $matchedVariant = \App\Models\ProductVariant::where(fn ($q) => $q
                ->where('barcode', $lookupCode)
                ->orWhere('sku', $lookupCode))
                ->whereHas('product', fn ($q) => $q->where('is_active', true)->where(Setting::activeBusinessScope()))
                ->first();
            if ($matchedVariant) {
                $product = Product::with('category', 'branchStock', 'variants')
                    ->whereKey($matchedVariant->product_id)
                    ->first();
                $matchedVariantId = $matchedVariant->id;
            }
        }

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => "No product found for code \"{$code}\".",
            ], 404);
        }

        $payload = $product->setSaleBranch($request->user()->branch_id)->toArray();
        if ($matchedVariantId) {
            $payload['matched_variant_id'] = $matchedVariantId;
        }
        if ($parsedWeight) {
            $payload['weight_barcode'] = $parsedWeight;
            $payload['weighable'] = true;
        }

        return response()->json([
            'success' => true,
            'message' => 'Product found',
            'data' => $payload,
        ]);
    }

    public function show(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        return response()->json([
            'success' => true,
            'message' => 'Product retrieved successfully',
            'data' => $product->load('category', 'brand', 'unit', 'variants', 'batches', 'serials', 'branchStock', 'productUnits.unit')->setSaleBranch($request->user()->branch_id),
        ]);
    }

    public function store(StoreProductRequest $request)
    {
        $data = $request->validated();
        if (empty($data['sku'])) {
            $data['sku'] = $this->uniqueSku();
        }

        // Ownership: a product can only be created for the ACTIVE business type.
        // A client that sends a different business_type is rejected; a client
        // that sends none is assigned the active business type.
        $activeType = Setting::activeBusinessType();
        if (isset($data['business_type']) && $data['business_type'] !== $activeType) {
            return response()->json([
                'success' => false,
                'message' => 'Products can only be created for the active business type.',
            ], 403);
        }
        $data['business_type'] = $activeType;

        // The product's category (and unit) must be owned by the same business.
        // A client cannot attach another business's category/unit to this product.
        $ownership = $this->assertCatalogOwnership($data['category_id'] ?? null, $data['unit_id'] ?? null, $data['brand_id'] ?? null);
        if ($ownership !== null) {
            return response()->json(['success' => false, 'message' => $ownership], 422);
        }

        $initialStock = round((float) ($data['stock_quantity'] ?? 0), 3);
        $data['stock_quantity'] = 0; // applied via adjustStock below so history is accurate

        $product = Product::create($data);

        if (array_key_exists('product_units', $data)) {
            $this->syncProductUnits($product, $data['product_units'] ?? []);
        }

        if ($initialStock > 0) {
            $product->adjustStock($initialStock, 'initial', 'Initial stock', $request->user()->id, $request->user()->branch_id);
        }

        app(AuditService::class)->log('product.created', $request->user()->id, ['name' => $product->name, 'sku' => $product->sku], 'Product created', Product::class, $product->id);

        return response()->json([
            'success' => true,
            'message' => 'Product created successfully',
            'data' => $product->load('category', 'brand', 'unit', 'variants', 'productUnits.unit')->setSaleBranch($request->user()->branch_id),
        ], 201);
    }

    public function update(StoreProductRequest $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);
        $data = $request->validated();

        // Never let a client re-tag a product to another business type.
        if (isset($data['business_type']) && $data['business_type'] !== Setting::activeBusinessType()) {
            return response()->json([
                'success' => false,
                'message' => 'A product cannot be moved to another business type.',
            ], 403);
        }

        // The product's category (and unit) must belong to the active business.
        $ownership = $this->assertCatalogOwnership($data['category_id'] ?? null, $data['unit_id'] ?? null, $data['brand_id'] ?? null);
        if ($ownership !== null) {
            return response()->json(['success' => false, 'message' => $ownership], 422);
        }

        $oldStock = round((float) $product->stock_quantity, 3);
        $product->update($data);

        if (array_key_exists('product_units', $data)) {
            $this->syncProductUnits($product, $data['product_units'] ?? []);
        }

        // Record a stock adjustment when the quantity changes outside a sale,
        // and mirror it onto the acting user's branch allocation.
        $newStock = round((float) $product->stock_quantity, 3);
        if ($newStock !== $oldStock) {
            $delta = $newStock - $oldStock;
            $product->stockAdjustments()->create([
                'user_id' => $request->user()->id,
                'branch_id' => $request->user()->branch_id,
                'type' => $delta > 0 ? 'restock' : 'adjustment',
                'quantity_change' => $delta,
                'stock_before' => $oldStock,
                'stock_after' => $newStock,
                'reason' => 'Stock edited in product form',
            ]);
            $product->adjustBranchStock($request->user()->branch_id, $delta);
        }

        app(AuditService::class)->log('product.updated', $request->user()->id, ['name' => $product->name, 'sku' => $product->sku], 'Product updated', Product::class, $product->id);

        return response()->json([
            'success' => true,
            'message' => 'Product updated successfully',
            'data' => $product->fresh('category', 'brand', 'unit', 'variants', 'batches', 'serials', 'productUnits.unit', 'branchStock')->setSaleBranch($request->user()->branch_id),
        ]);
    }

    /**
     * Replace a product's selling units (multi-unit grocery packaging). The
     * product's single unit_id remains the BASE unit; these rows add alternative
     * units with a conversion factor and an optional per-unit price.
     */
    private function syncProductUnits(Product $product, array $units): void
    {
        $product->productUnits()->delete();

        foreach ($units as $u) {
            $product->productUnits()->create([
                'unit_id' => $u['unit_id'],
                'conversion_factor' => (float) ($u['conversion_factor'] ?? 1),
                'price' => isset($u['price']) && $u['price'] !== '' ? (float) $u['price'] : null,
                'is_default' => (bool) ($u['is_default'] ?? false),
            ]);
        }
    }

    /**
     * Upload/replace the product image.
     */
    public function storeImage(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,webp,gif|max:2048',
        ]);

        if ($product->image) {
            \Storage::disk('public')->delete($product->image);
        }

        $path = $request->file('image')->store('products', 'public');
        $product->update(['image' => $path]);

        return response()->json([
            'success' => true,
            'message' => 'Product image updated',
            'data' => $product->fresh('category'),
        ]);
    }

    /**
     * Remove the product image (does not delete the product itself).
     */
    public function destroyImage(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        if ($product->image) {
            \Storage::disk('public')->delete($product->image);
            $product->update(['image' => null]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Product image removed',
            'data' => $product->fresh('category'),
        ]);
    }

    public function destroy(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        if ($product->image) {
            \Storage::disk('public')->delete($product->image);
        }
        $product->delete();

        app(AuditService::class)->log('product.deleted', auth()->id(), ['name' => $product->name, 'sku' => $product->sku], 'Product deleted', Product::class, $product->id);

        return response()->json([
            'success' => true,
            'message' => 'Product deleted successfully',
        ]);
    }

    /**
     * Bulk actions for products (admin only). Scoped to the active business
     * type by HandlesBulkActions so selected products from another vertical can
     * never be processed together with this business's products.
     *
     * Supported actions (whitelisted):
     *   - delete       soft-delete (Product uses SoftDeletes)
     *   - restore      restore soft-deleted products
     *   - activate     is_active = true
     *   - deactivate   is_active = false
     *   - edit         bulk-edit editable fields with replace/increase/decrease/
     *                  percent_increase/percent_decrease strategies
     *   - move         assign a common category / brand / supplier / warehouse /
     *                  branch / unit to every selected product
     *   - copy         duplicate selected products (new SKU, no stock, no history)
     *   - set-status   set a common status (e.g. is_clearance, tracks_stock)
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Product::query(), [
            'delete' => function (Collection $rows) {
                foreach ($rows as $row) {
                    if ($row->image) {
                        \Storage::disk('public')->delete($row->image);
                    }
                    $row->delete();
                    app(AuditService::class)->log('product.deleted', auth()->id(), ['name' => $row->name, 'sku' => $row->sku], 'Product deleted (bulk)', Product::class, $row->id);
                }

                return ['processed' => $rows->count()];
            },
            'restore' => function (Collection $rows) {
                $restored = 0;
                foreach ($rows as $row) {
                    $row->restore();
                    $restored++;
                }

                return ['processed' => $restored];
            },
            'activate' => fn (Collection $rows) => $rows->each->update(['is_active' => true])->count(),
            'deactivate' => fn (Collection $rows) => $rows->each->update(['is_active' => false])->count(),
            'edit' => fn (Collection $rows) => $this->bulkEditProducts($request, $rows),
            'move' => fn (Collection $rows) => $this->bulkMoveProducts($request, $rows),
            'copy' => fn (Collection $rows) => $this->bulkCopyProducts($request, $rows),
            'set-status' => fn (Collection $rows) => $this->bulkSetProductStatus($request, $rows),
        ], 'products');
    }

    /**
     * Bulk-edit product fields. Only the fields present in `fields` are written;
     * everything else on a product is preserved. Numeric fields accept the
     * replace / increase / decrease / percent_increase / percent_decrease
     * strategies. Returns per-record success/failure details.
     */
    private function bulkEditProducts(Request $request, Collection $rows): array
    {
        $data = $request->validate([
            'fields' => 'required|array',
            'fields.category_id' => 'nullable|integer',
            'fields.brand_id' => 'nullable|integer',
            'fields.unit_id' => 'nullable|integer',
            'fields.branch_id' => 'nullable|integer',
            'fields.purchase_price' => 'nullable|numeric|min:0',
            'fields.selling_price' => 'nullable|numeric|min:0',
            'fields.wholesale_price' => 'nullable|numeric|min:0',
            'fields.min_order_qty' => 'nullable|integer|min:0',
            'fields.low_stock_threshold' => 'nullable|integer|min:0',
            'fields.discount_percent' => 'nullable|numeric|min:0|max:100',
            'fields.loyalty_points' => 'nullable|integer|min:0',
            'fields.is_active' => 'nullable|boolean',
            'fields.tracks_stock' => 'nullable|boolean',
            'fields.is_clearance' => 'nullable|boolean',
            'strategy' => 'sometimes|in:replace,increase,decrease,percent_increase,percent_decrease',
            'preview' => 'sometimes|boolean',
        ]);

        $strategy = $data['strategy'] ?? 'replace';
        $preview = ! empty($data['preview']);
        $fields = $data['fields'];

        // Numeric fields that support the arithmetic strategies. Non-numeric
        // fields always use replace.
        $numericFields = ['purchase_price', 'selling_price', 'wholesale_price', 'min_order_qty', 'low_stock_threshold', 'discount_percent', 'loyalty_points'];

        // Validate any referenced category/brand/unit belongs to the active business.
        foreach (['category_id', 'brand_id', 'unit_id', 'branch_id'] as $fk) {
            if (! empty($fields[$fk])) {
                $target = $this->resolveBulkTarget(
                    match ($fk) {
                        'category_id' => \App\Models\Category::class,
                        'brand_id' => \App\Models\Brand::class,
                        'unit_id' => \App\Models\Unit::class,
                        'branch_id' => \App\Models\Branch::class,
                    },
                    (int) $fields[$fk]
                );
                if ($target === null) {
                    return ['processed' => 0, 'failed' => $rows->count(), 'errors' => ["The selected {$fk} does not belong to the active business."]];
                }
            }
        }

        $updated = 0;
        $failed = [];
        $previewRows = [];

        foreach ($rows as $row) {
            $changes = [];
            foreach ($fields as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                if (in_array($key, $numericFields, true)) {
                    $changes[$key] = $this->applyNumericStrategy($row->{$key}, $strategy, $value);
                } else {
                    $changes[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value;
                }
            }

            if ($preview) {
                $previewRows[] = [
                    'id' => $row->id,
                    'name' => $row->name,
                    'changes' => $changes,
                ];
                continue;
            }

            if (! empty($changes)) {
                $row->update($changes);
                $updated++;
            }
        }

        if ($preview) {
            return ['preview' => true, 'processed' => $rows->count(), 'rows' => $previewRows];
        }

        app(AuditService::class)->log('product.bulk_edit', auth()->id(), [
            'fields' => array_keys($fields), 'strategy' => $strategy, 'count' => $updated,
        ], 'Bulk product edit applied');

        return ['processed' => $updated, 'failed' => count($failed)];
    }

    /**
     * Bulk-move products to a common category / brand / unit / branch. The
     * target must belong to the active business (validated above); a null target
     * clears the field.
     */
    private function bulkMoveProducts(Request $request, Collection $rows): array
    {
        $data = $request->validate([
            'target' => 'required|string|in:category_id,brand_id,unit_id,branch_id',
            'value' => 'nullable|integer',
        ]);

        $field = $data['target'];
        $value = $data['value'] ?? null;

        if ($value !== null) {
            $target = $this->resolveBulkTarget(
                match ($field) {
                    'category_id' => \App\Models\Category::class,
                    'brand_id' => \App\Models\Brand::class,
                    'unit_id' => \App\Models\Unit::class,
                    'branch_id' => \App\Models\Branch::class,
                },
                (int) $value
            );
            if ($target === null) {
                return ['processed' => 0, 'failed' => $rows->count(), 'errors' => ['The selected target does not belong to the active business.']];
            }
        }

        $updated = 0;
        foreach ($rows as $row) {
            $row->update([$field => $value]);
            $updated++;
        }

        app(AuditService::class)->log('product.bulk_move', auth()->id(), ['field' => $field, 'value' => $value, 'count' => $updated], 'Bulk product move applied');

        return ['processed' => $updated];
    }

    /**
     * Bulk-copy / duplicate selected products. A copy gets a new unique SKU,
     * no stock (tracks_stock stays but stock_quantity is 0 so a duplicate never
     * silently doubles on-hand), no image file, and NEVER copies order/purchase/
     * stock history. Category/brand/unit references are preserved (they are
     * business-shared attributes).
     */
    private function bulkCopyProducts(Request $request, Collection $rows): array
    {
        $created = [];
        $skipped = [];

        foreach ($rows as $row) {
            try {
                $new = $row->replicate();
                $new->name = $row->name.' (Copy)';
                $new->sku = $this->uniqueSku();
                // A duplicate never carries forward a barcode (would collide on
                // a unique index) or stock; the operator adds fresh stock.
                $new->barcode = null;
                $new->stock_quantity = 0;
                $new->is_active = false;
                $new->save();

                // Copy product-units (multi-unit grocery packaging), not stock.
                if ($row->relationLoaded('productUnits')) {
                    foreach ($row->productUnits as $pu) {
                        $new->productUnits()->create($pu->only(['unit_id', 'conversion_factor', 'price', 'is_default']));
                    }
                }

                $created[] = $new->id;
                app(AuditService::class)->log('product.copied', auth()->id(), ['from' => $row->id, 'to' => $new->id], 'Product duplicated (bulk)', Product::class, $new->id);
            } catch (\Throwable $e) {
                $skipped[] = $row->id;
            }
        }

        return ['processed' => count($created), 'created' => $created, 'skipped' => $skipped];
    }

    /**
     * Bulk-set product status flags (is_clearance / tracks_stock / is_active).
     */
    private function bulkSetProductStatus(Request $request, Collection $rows): array
    {
        $data = $request->validate([
            'status' => 'required|string|in:is_clearance,tracks_stock,is_active',
            'value' => 'required|boolean',
        ]);

        $updated = 0;
        foreach ($rows as $row) {
            $row->update([$data['status'] => $data['value']]);
            $updated++;
        }

        app(AuditService::class)->log('product.bulk_status', auth()->id(), ['status' => $data['status'], 'value' => $data['value'], 'count' => $updated], 'Bulk product status update');

        return ['processed' => $updated];
    }

    /**
     * Guard: reject access to a product that does not belong to the active
     * business type. Prevents cross-business access by manipulating a product ID.
     * A NULL business_type (legacy) is treated as belonging (safe migration).
     */
    private function assertProductInActiveBusiness(Product $product): void
    {
        if (! $this->belongsToActiveBusiness($product->business_type)) {
            abort(403, 'This product belongs to another business type.');
        }
    }

    /**
     * A record belongs to the active business when it is untagged (legacy) or
     * explicitly tagged with the active type. Mirrors GuardsBusinessType.
     */
    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }

    /**
     * Validate that a product's category / unit / brand references are owned by
     * the ACTIVE business type. Returns an error message when a reference belongs
     * to another business (or points at a non-existent row), null when valid.
     *
     * Categories and units are tagged with a business_type. A null (untagged)
     * reference is treated as belonging so legacy data is never blocked. Brands
     * are a shared attribute (no business_type column), so they are only checked
     * for existence.
     */
    private function assertCatalogOwnership(?int $categoryId, ?int $unitId, ?int $brandId): ?string
    {
        if ($categoryId !== null) {
            $categoryType = Category::whereKey($categoryId)->value('business_type');
            if (! $this->belongsToActiveBusiness($categoryType)) {
                return 'The selected category belongs to another business type.';
            }
        }

        if ($unitId !== null) {
            $unitType = \App\Models\Unit::whereKey($unitId)->value('business_type');
            if (! $this->belongsToActiveBusiness($unitType)) {
                return 'The selected unit belongs to another business type.';
            }
        }

        if ($brandId !== null && ! \App\Models\Brand::whereKey($brandId)->exists()) {
            return 'The selected brand does not exist.';
        }

        return null;
    }

    private function uniqueSku(): string
    {
        do {
            $sku = 'SKU-'.strtoupper(Str::random(8));
        } while (Product::where('sku', $sku)->exists());

        return $sku;
    }

    /**
     * Export the product catalog as CSV (respects the same ?category / ?q
     * filters as index). Returns the CSV text + filename so the frontend can
     * trigger a download. Admin-only.
     */
    public function export(Request $request)
    {
        $query = Product::with('category')
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->string('q').'%';
                $q->where(fn ($w) => $w
                    ->where('name', 'like', $term)
                    ->orWhere('generic_name', 'like', $term)
                    ->orWhere('dosage_strength', 'like', $term));
            })
            ->when($request->filled('category'), function ($q) use ($request) {
                $q->whereHas('category', fn ($cq) => $cq->where('slug', $request->string('category')));
            })
            ->where(Setting::activeBusinessScope())
            ->orderBy('name');

        $products = $query->get();
        $rows = [self::CSV_COLUMNS];
        foreach ($products as $p) {
            $rows[] = [
                $p->name,
                $p->sku,
                $p->barcode,
                $p->category?->name,
                $p->description,
                $p->emoji,
                $p->purchase_price,
                $p->selling_price,
                $p->stock_quantity,
                $p->low_stock_threshold,
                $p->expiry_date?->toDateString(),
                $p->is_active ? '1' : '0',
                $p->business_type,
                $p->wholesale_price,
                $p->min_order_qty,
                $p->is_weighable ? '1' : '0',
                $p->weight_value,
                $p->perishable ? '1' : '0',
                $p->generic_name,
                $p->dosage_strength,
                $p->is_controlled ? '1' : '0',
                $p->discount_percent,
                $p->loyalty_points,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Product export ready.',
            'data' => [
                'filename' => 'products-'.now()->format('Ymd-His').'.csv',
                'csv' => $this->toCsv($rows),
                'count' => count($products),
            ],
        ]);
    }

    /**
     * Bulk import products from an uploaded CSV file or a JSON `rows` array.
     * Rows are matched to existing products by SKU then barcode (update) or
     * created otherwise. A category is matched by name (case-insensitive) and
     * must already exist — never silently created. Initial stock is recorded
     * through the real stock-adjustment history. Returns a per-row summary.
     * Admin-only.
     */
    public function import(Request $request)
    {
        // M4 (security-reviewer, 2026-12-15): validate the uploaded file BEFORE
        // reading it — an unvalidated CSV upload was a DoS / arbitrary-content
        // vector (no mime/size bound). Rows array (JSON import) is unaffected.
        if ($request->hasFile('file')) {
            $request->validate([
                'file' => 'required|file|mimes:csv,txt|max:5120',
            ]);
        }

        $rows = $request->input('rows');
        if (! is_array($rows) && $request->hasFile('file')) {
            $rows = $this->parseCsv((string) $request->file('file')->get());
        }
        if (! is_array($rows) || count($rows) === 0) {
            return response()->json([
                'success' => false,
                'message' => 'No rows to import. Provide a CSV file or a rows array.',
            ], 422);
        }

        // Strip a header row: it is a header when any of its cells matches a
        // known column name. Lenient so both current and legacy exports import.
        $first = array_values($rows[0]);
        $lower = array_map('strtolower', array_map(fn ($v) => (string) $v, $first));
        if (count(array_intersect($lower, self::CSV_COLUMNS)) > 0) {
            array_shift($rows);
        }

        $created = 0;
        $updated = 0;
        $errors = [];
        $i = 0;

        foreach ($rows as $row) {
            $i++;
            $line = $i + 1; // +1 for the (possibly stripped) header
            try {
                $data = $this->normalizeRow($row, Setting::activeBusinessType());
                // Import safety: products can only enter the ACTIVE business type.
                // Any business_type value in the file is overridden so an import
                // can never assign products to the wrong vertical.
                $data['business_type'] = Setting::activeBusinessType();

                $existing = null;
                if (! empty($data['sku'])) {
                    $existing = Product::where('sku', $data['sku'])
                        ->where(fn ($q) => $q->where('business_type', $data['business_type'])->orWhereNull('business_type'))
                        ->first();
                }
                if (! $existing && ! empty($data['barcode'])) {
                    $existing = Product::where('barcode', $data['barcode'])
                        ->where(fn ($q) => $q->where('business_type', $data['business_type'])->orWhereNull('business_type'))
                        ->first();
                }

                // A SKU/barcode that exists ONLY under a DIFFERENT business type
                // must never be re-tagged or updated here: refuse that row so an
                // import can never overwrite another vertical's catalog. Untagged
                // (legacy) records are treated as belonging (safe migration).
                if (! $existing) {
                    $crossBusiness = Product::query()
                        ->where(function ($q) use ($data) {
                            if (! empty($data['sku'])) {
                                $q->orWhere('sku', $data['sku']);
                            }
                            if (! empty($data['barcode'])) {
                                $q->orWhere('barcode', $data['barcode']);
                            }
                        })
                        ->whereNotNull('business_type')
                        ->where('business_type', '!=', $data['business_type'])
                        ->exists();

                    if ($crossBusiness) {
                        $code = $data['sku'] ?? $data['barcode'] ?? 'unknown';
                        throw new \InvalidArgumentException("SKU/barcode \"{$code}\" belongs to another business type — row skipped.");
                    }
                }

                if ($existing) {
                    $oldStock = round((float) $existing->stock_quantity, 3);
                    $targetStock = round((float) ($data['stock_quantity'] ?? $oldStock), 3);
                    // update() must not change stock directly — adjustStock below
                    // applies the delta once (and records the history row).
                    $data['stock_quantity'] = $oldStock;
                    $existing->update($data);
                    if ($targetStock !== $oldStock) {
                        $existing->adjustStock(
                            $targetStock - $oldStock,
                            $targetStock > $oldStock ? 'restock' : 'adjustment',
                            'Bulk import update',
                            $request->user()->id,
                            $request->user()->branch_id
                        );
                    }
                    $updated++;
                } else {
                    $initial = round((float) ($data['stock_quantity'] ?? 0), 3);
                    $data['stock_quantity'] = 0; // applied below so history is accurate
                    $product = Product::create($data);
                    if ($initial > 0) {
                        $product->adjustStock($initial, 'initial', 'Bulk import', $request->user()->id, $request->user()->branch_id);
                    }
                    $created++;
                }
            } catch (\Throwable $e) {
                $errors[] = ['line' => $line, 'message' => $e->getMessage()];
            }
        }

        app(AuditService::class)->log('product.import', $request->user()->id, ['created' => $created, 'updated' => $updated, 'failed' => count($errors)], 'Bulk product import');

        return response()->json([
            'success' => true,
            'message' => "Import finished: {$created} created, {$updated} updated, ".count($errors)." failed.",
            'data' => [
                'created' => $created,
                'updated' => $updated,
                'failed' => count($errors),
                'errors' => array_slice($errors, 0, 50),
            ],
        ]);
    }

    /**
     * Map a CSV row (positional or associative) to validated product fields.
     *
     * The $activeType is the business type the import targets: the category is
     * matched within that business only, so a row can never pick up another
     * business's category (cross-business contamination).
     */
    private function normalizeRow(array $row, ?string $activeType = null): array
    {
        $a = $this->rowToAssoc($row);

        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('name is required');
        }

        $categoryName = trim((string) ($a['category'] ?? ''));
        $categoryId = null;
        if ($categoryName !== '') {
            $activeType = $activeType ?? Setting::activeBusinessType();
            $category = Category::where('name', $categoryName)
                ->where(fn ($q) => $q->where('business_type', $activeType)->orWhereNull('business_type'))
                ->first();
            if (! $category) {
                // A category with this name exists only under a different business
                // — refuse to attach it to a product in this business.
                $other = Category::where('name', $categoryName)
                    ->whereNotNull('business_type')
                    ->where('business_type', '!=', $activeType)
                    ->exists();
                if ($other) {
                    throw new \InvalidArgumentException("category \"{$categoryName}\" belongs to another business type — create it in this business first");
                }
                throw new \InvalidArgumentException("category \"{$categoryName}\" not found — create it first");
            }
            $categoryId = $category->id;
        }

        if (($a['purchase_price'] ?? '') === '' || ! is_numeric($a['purchase_price'])) {
            throw new \InvalidArgumentException('purchase_price is required and must be numeric');
        }
        if (($a['selling_price'] ?? '') === '' || ! is_numeric($a['selling_price'])) {
            throw new \InvalidArgumentException('selling_price is required and must be numeric');
        }

        $data = [
            'category_id' => $categoryId,
            'business_type' => ($a['business_type'] ?? '') !== '' ? (string) $a['business_type'] : null,
            'name' => $name,
            'sku' => ($a['sku'] ?? '') !== '' ? (string) $a['sku'] : null,
            'barcode' => ($a['barcode'] ?? '') !== '' ? (string) $a['barcode'] : null,
            'description' => ($a['description'] ?? '') !== '' ? (string) $a['description'] : null,
            'emoji' => ($a['emoji'] ?? '') !== '' ? (string) $a['emoji'] : null,
            'purchase_price' => (float) $a['purchase_price'],
            'selling_price' => (float) $a['selling_price'],
            'wholesale_price' => ($a['wholesale_price'] ?? '') !== '' ? (float) $a['wholesale_price'] : null,
            'min_order_qty' => max(0, (int) ($a['min_order_qty'] ?? 0)),
            'is_weighable' => $this->toBool($a['is_weighable'] ?? '0'),
            'weight_value' => ($a['weight_value'] ?? '') !== '' ? (float) $a['weight_value'] : null,
            'perishable' => $this->toBool($a['perishable'] ?? '0'),
            'generic_name' => ($a['generic_name'] ?? '') !== '' ? (string) $a['generic_name'] : null,
            'dosage_strength' => ($a['dosage_strength'] ?? '') !== '' ? (string) $a['dosage_strength'] : null,
            'is_controlled' => $this->toBool($a['is_controlled'] ?? '0'),
            'discount_percent' => ($a['discount_percent'] ?? '') !== '' ? min(100, max(0, (float) $a['discount_percent'])) : null,
            'loyalty_points' => max(0, (int) ($a['loyalty_points'] ?? 0)),
            'stock_quantity' => max(0, (float) ($a['stock_quantity'] ?? 0)),
            'low_stock_threshold' => max(0, (int) ($a['low_stock_threshold'] ?? 0)),
            'is_active' => $this->toBool($a['is_active'] ?? '1'),
        ];
        if (($a['expiry_date'] ?? '') !== '') {
            $data['expiry_date'] = (string) $a['expiry_date'];
        }

        // Per-vertical isolation: a universal CSV export carries EVERY business-
        // specific column, so an import into e.g. a restaurant must not pick up
        // wholesale, medical or weight-pricing fields. Drop any attribute that
        // is not relevant to the target business type (silently — the column is
        // simply irrelevant to this vertical). `is_controlled` is medical-only.
        $type = $activeType ?? Setting::activeBusinessType();
        $allowed = \App\Support\BusinessType::productAttributesFor($type);
        if ($type === \App\Support\BusinessType::MEDICAL) {
            $allowed[] = 'is_controlled';
        }
        foreach (StoreProductRequest::BUSINESS_ATTRIBUTE_KEYS as $key) {
            if (! in_array($key, $allowed, true)) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    private function rowToAssoc(array $row): array
    {
        // Already associative (string keys)?
        if (array_keys($row) !== range(0, count($row) - 1)) {
            return $row;
        }

        $out = [];
        foreach (self::CSV_COLUMNS as $idx => $col) {
            $out[$col] = $row[$idx] ?? null;
        }

        return $out;
    }

    private function parseCsv(string $content): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($content)) as $line) {
            if ($line === '') {
                continue;
            }
            $rows[] = str_getcsv($line);
        }

        return $rows;
    }

    private function toCsv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($fh, $row);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }

    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
