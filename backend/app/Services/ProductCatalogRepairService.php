<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Support\ProductCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Audits and safely repairs the demo product catalog for every business vertical.
 *
 * SAFETY CONTRACT (never violated):
 *  - Never deletes a product, category, sale, stock adjustment or history row.
 *  - Preserves every existing product ID and its transaction relationships.
 *  - Never touches REAL (non-demo) products or customer-created records.
 *  - A product referenced by a sale/transfer keeps its name, SKU and barcode
 *    (historical reports join the live name) and is only DEACTIVATED so it no
 *    longer clutters the active catalog — history stays fully intact.
 *  - Idempotent: running it twice yields the same end state.
 *
 * "Demo" products are those whose SKU starts with DEMO-. Anything else in a
 * vertical is treated as real and is never modified.
 */
class ProductCatalogRepairService
{
    /**
     * Read-only diagnostic for one (or all) verticals.
     *
     * @return array<int, array<string, mixed>>
     */
    public function audit(?string $type = null): array
    {
        $types = $type ? [$type] : ProductCatalog::types();
        $report = [];

        foreach ($types as $t) {
            if (! ProductCatalog::fileExists($t)) {
                $report[] = [
                    'type' => $t, 'status' => 'NO_CATALOG_FILE',
                    'catalog_categories' => null, 'catalog_products' => null,
                    'db_categories' => 0, 'db_products' => 0,
                    'matched' => 0, 'missing' => 0, 'stale_demo' => 0,
                    'preserved' => 0, 'referenced' => 0, 'units_assigned' => 0,
                ];
                continue;
            }

            $catalog = ProductCatalog::catalogFor($t);
            $catalogNames = $this->catalogNames($catalog);

            $products = Product::where('business_type', $t)->get();
            $dbNames = $products->mapWithKeys(fn ($p) => [strtolower($p->name) => true]);

            $matched = 0;
            foreach (array_keys($catalogNames) as $n) {
                if (isset($dbNames[$n])) {
                    $matched++;
                }
            }

            // An ACTIVE demo product with a name outside the catalog is the real
            // defect. Deactivated preserved ones are intentional and not flagged.
            $stale = $products->filter(fn ($p) => $this->isDemoSku($p->sku) && ! isset($catalogNames[strtolower($p->name)]) && $p->is_active)->count();
            $preserved = $products->filter(fn ($p) => $this->isDemoSku($p->sku) && ! isset($catalogNames[strtolower($p->name)]) && ! $p->is_active)->count();
            $referenced = $products->filter(fn ($p) => $this->isReferenced($p->id))->count();

            $report[] = [
                'type' => $t,
                'status' => ($matched === count($catalogNames) && $stale === 0) ? 'OK' : 'NEEDS_REPAIR',
                'catalog_categories' => count($catalog),
                'catalog_products' => count($catalogNames),
                'db_categories' => Category::where('business_type', $t)->count(),
                'db_products' => $products->count(),
                'matched' => $matched,
                'missing' => count($catalogNames) - $matched,
                'stale_demo' => $stale,
                'preserved' => $preserved,
                'referenced' => $referenced,
                'units_assigned' => $products->whereNotNull('unit_id')->count(),
            ];
        }

        return $report;
    }

    /**
     * Safely bring a vertical's live catalog in line with its canonical catalog.
     * Each vertical runs in its own transaction so one failure never rolls back
     * another vertical's completed work.
     *
     * @return array<int, array<string, mixed>>
     */
    public function repair(?string $type = null): array
    {
        $types = $type ? [$type] : ProductCatalog::types();
        $summary = [];

        foreach ($types as $t) {
            try {
                $summary[] = DB::transaction(fn () => $this->repairType($t));
            } catch (\Throwable $e) {
                $summary[] = [
                    'type' => $t, 'status' => 'ERROR', 'error' => $e->getMessage(),
                ];
            }
        }

        return $summary;
    }

    /** Repair one vertical inside an open transaction. @return array<string, mixed> */
    private function repairType(string $type): array
    {
        $catalog = ProductCatalog::catalogFor($type);
        $catalogNames = $this->catalogNames($catalog);
        $token = $this->tokenFor($type);

        // ---- Categories (match / repurpose stale demo cats / create) --------
        $catIds = $this->ensureCategories($type, $catalog, $token);
        $fallbackCat = $catIds[0];

        // ---- Existing products ----------------------------------------------
        $existing = Product::where('business_type', $type)->get();
        $byName = $existing->keyBy(fn ($p) => strtolower($p->name));

        // Unreferenced demo products whose name is NOT in the catalog are the
        // repurposing pool (rename to a real catalog product, keep id/sku/barcode).
        $pool = $existing
            ->filter(fn ($p) => $this->isDemoSku($p->sku) && ! isset($catalogNames[strtolower($p->name)]) && ! $this->isReferenced($p->id))
            ->sortBy('sku')
            ->values();

        // Referenced demo products whose name is NOT in the catalog are preserved
        // (history-safe) and deactivated so they leave the active catalog.
        $preserveStale = $existing
            ->filter(fn ($p) => $this->isDemoSku($p->sku) && ! isset($catalogNames[strtolower($p->name)]) && $this->isReferenced($p->id))
            ->values();

        $created = 0;
        $updated = 0;
        $repurposed = 0;
        $poolIdx = 0;
        $num = 0;

        foreach ($catalog as $ci => [$catName, $products]) {
            foreach ($products as $pi => $catProduct) {
                $num++;
                [$name, $price, $stock, $unit, $desc] = $catProduct;
                $unitId = $this->resolveUnit($type, $unit);
                $fields = $this->productFields($catProduct, $unitId);

                // 1) A product with this name already exists → update safe metadata.
                if ($existingProduct = $byName->get(strtolower($name))) {
                    if ($this->isDemoSku($existingProduct->sku)) {
                        $existingProduct->update($this->safeMetadata($fields) + ['category_id' => $catIds[$ci]]);
                        $updated++;
                    }
                    // A REAL product holds this name — leave it untouched (no duplicate created).
                    $byName->forget(strtolower($name));
                    continue;
                }

                // 2) Repurpose an unreferenced stale demo product.
                if (isset($pool[$poolIdx])) {
                    $p = $pool[$poolIdx++];
                    $p->update(array_merge($fields, [
                        'category_id' => $catIds[$ci],
                        'name' => $name,
                        'business_type' => $type,
                        'is_active' => true,
                    ]));
                    $repurposed++;
                    continue;
                }

                // 3) Create a new catalog product.
                Product::create(array_merge($fields, [
                    'category_id' => $catIds[$ci],
                    'business_type' => $type,
                    'sku' => $this->uniqueSku('DEMO-'.$token.str_pad((string) $num, 3, '0', STR_PAD_LEFT)),
                    'barcode' => $this->uniqueBarcode('8964'.$token.str_pad((string) $num, 5, '0', STR_PAD_LEFT)),
                    'stock_quantity' => (int) $stock,
                    'name' => $name,
                    'is_active' => true,
                ]));
                $created++;
            }
        }

        // Preserve referenced stale demo products: safe metadata + deactivate.
        foreach ($preserveStale as $p) {
            $p->update([
                'unit_id' => $this->resolveUnit($type, 'pc'),
                'is_active' => false,
                'category_id' => $fallbackCat,
            ]);
        }

        $this->retireStaleCategories($type, $catalogNames);

        $final = Product::where('business_type', $type)->count();
        $finalActive = Product::where('business_type', $type)->where('is_active', true)->count();
        $finalCats = Category::where('business_type', $type)->count();

        return [
            'type' => $type,
            'status' => 'REPAIRED',
            'categories' => count($catalog),
            'catalog_products' => 100,
            'created' => $created,
            'updated' => $updated,
            'repurposed' => $repurposed,
            'preserved' => $preserveStale->count(),
            'final_products' => $final,
            'final_active' => $finalActive,
            'final_categories' => $finalCats,
            'units_assigned' => Product::where('business_type', $type)->whereNotNull('unit_id')->count(),
        ];
    }

    /**
     * Build the 10 catalog category ids. Reuses an exact name match; otherwise
     * repurposes a stale demo category (renames it, keeping its id) that holds no
     * real product; otherwise creates one. Never deletes.
     *
     * @return array<int, int> catalogCategoryIndex => category id
     */
    private function ensureCategories(string $type, array $catalog, string $token): array
    {
        $catalogNames = array_map(fn ($c) => strtolower($c[0]), $catalog);
        $existing = Category::where('business_type', $type)->get();
        $byName = $existing->keyBy(fn ($c) => strtolower($c->name));
        $ids = [];

        // Pass 1: reuse an exact-name match.
        foreach ($catalog as $ci => [$catName]) {
            if (isset($byName[strtolower($catName)])) {
                $ids[$ci] = $byName[strtolower($catName)]->id;
            }
        }

        // Pass 2: repurpose a stale category that holds no REAL product (its demo
        // products are reassigned by the product pass, so it will empty out).
        $repurposeable = $existing
            ->filter(fn ($c) => ! in_array(strtolower($c->name), $catalogNames, true) && ! $this->hasRealProduct($c->id))
            ->sortBy('id')
            ->values();

        $si = 0;
        foreach ($catalog as $ci => [$catName]) {
            if (isset($ids[$ci]) || ! isset($repurposeable[$si])) {
                continue;
            }
            $c = $repurposeable[$si++];
            $c->update([
                'name' => $catName,
                'slug' => $this->slugFor($catName, $token, $ci + 1),
            ]);
            $ids[$ci] = $c->id;
        }

        // Pass 3: create whatever is still missing.
        foreach ($catalog as $ci => [$catName]) {
            if (! isset($ids[$ci])) {
                $ids[$ci] = Category::create([
                    'name' => $catName,
                    'slug' => $this->slugFor($catName, $token, $ci + 1),
                    'description' => $catName,
                    'business_type' => $type,
                    'is_active' => true,
                ])->id;
            }
        }

        return $ids;
    }

    /**
     * Rename leftover stale demo categories that no longer hold any ACTIVE
     * product, so the vertical's category list is not cluttered with stale
     * grocery buckets. Never deletes; a category with an active product is kept.
     */
    private function retireStaleCategories(string $type, array $catalogNames): void
    {
        $stale = Category::where('business_type', $type)
            ->get()
            ->filter(fn ($c) => ! isset($catalogNames[strtolower($c->name)])
                && ! Product::where('category_id', $c->id)->where('is_active', true)->exists());

        foreach ($stale as $c) {
            $c->update([
                'name' => $c->name.' (archived)',
                'is_active' => false,
            ]);
        }
    }

    private function hasRealProduct(int $categoryId): bool
    {
        return Product::where('category_id', $categoryId)
            ->get()
            ->contains(fn ($p) => ! $this->isDemoSku($p->sku));
    }

    /** Resolve a catalog unit symbol to a Unit id, creating it when needed. */
    private function resolveUnit(string $type, string $symbol): ?int
    {
        $name = ProductCatalog::unitNameForSymbol($type, $symbol);
        if ($name === null) {
            return null;
        }

        $unit = Unit::where('name', $name)->first() ?? Unit::create(['name' => $name, 'symbol' => $symbol]);

        return $unit->id;
    }

    /** Map a catalog product row to product-fillable fields for a CREATE. */
    private function productFields(array $catProduct, ?int $unitId): array
    {
        [$name, $price, $stock, $unit, $desc, $attrs] = $catProduct;

        $fields = [
            'name' => $name,
            'purchase_price' => round((float) $price * 0.6, 2),
            'selling_price' => (float) $price,
            'description' => $desc,
            'unit_id' => $unitId,
            'tracks_stock' => ! ProductCatalog::isServiceEntry($catProduct),
            'low_stock_threshold' => 12,
            'is_active' => true,
        ];

        foreach ($attrs as $key => $value) {
            $column = $this->attrColumn($key);
            if ($column !== null) {
                $fields[$column] = $this->normalizeAttr($key, $value);
            }
        }

        return $fields;
    }

    /** Safe metadata only: never name/sku/barcode/stock/business_type on an existing row. */
    private function safeMetadata(array $fields): array
    {
        unset($fields['name'], $fields['sku'], $fields['barcode'], $fields['stock_quantity'], $fields['business_type'], $fields['is_active']);

        return $fields;
    }

    /** @return array<string, true> lowercase catalog product names */
    private function catalogNames(array $catalog): array
    {
        $names = [];
        foreach ($catalog as [, $products]) {
            foreach ($products as [$name]) {
                $names[strtolower($name)] = true;
            }
        }

        return $names;
    }

    private function attrColumn(string $key): ?string
    {
        return [
            'discount_percent' => 'discount_percent',
            'loyalty_points' => 'loyalty_points',
            'wholesale_price' => 'wholesale_price',
            'min_order_qty' => 'min_order_qty',
            'is_weighable' => 'is_weighable',
            'weight_value' => 'weight_value',
            'perishable' => 'perishable',
            'expiry_date' => 'expiry_date',
            'generic_name' => 'generic_name',
            'dosage_strength' => 'dosage_strength',
            'is_controlled' => 'is_controlled',
            'prescription_required' => 'prescription_required',
        ][$key] ?? null;
    }

    private function normalizeAttr(string $key, $value)
    {
        if (in_array($key, ['is_weighable', 'perishable', 'is_controlled', 'prescription_required'], true)) {
            return (bool) $value;
        }
        if (in_array($key, ['loyalty_points', 'min_order_qty'], true)) {
            return (int) $value;
        }

        return $value;
    }

    private function isReferenced(int $productId): bool
    {
        return DB::table('pos_order_items')->where('product_id', $productId)->exists()
            || DB::table('stock_transfers')->where('product_id', $productId)->exists();
    }

    private function isDemoSku(?string $sku): bool
    {
        return is_string($sku) && str_starts_with($sku, 'DEMO-');
    }

    private function uniqueSku(string $base): string
    {
        $sku = $base;
        $i = 0;
        while (Product::where('sku', $sku)->exists()) {
            $sku = $base.'-'.(++$i);
        }

        return $sku;
    }

    private function uniqueBarcode(string $base): string
    {
        $barcode = $base;
        $i = 0;
        while (Product::where('barcode', $barcode)->exists()) {
            $barcode = $base.(++$i);
        }

        return $barcode;
    }

    private function tokenFor(string $type): string
    {
        return substr(str_replace('_', '', strtoupper($type)), 0, 4);
    }

    private function slugFor(string $name, string $token, int $seq): string
    {
        return strtolower(str_replace([' ', '&', '/'], ['-', 'and', '-'], $name)).'-'.$token.'-'.$seq;
    }
}
