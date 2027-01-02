<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bulk-create product variants from a size × colour matrix grid.
 *
 * Shared by the Garments and Retail verticals (both enable the `variant_matrix`
 * module). Every cell with a stock or price becomes a variant named
 * "colour / size". Barcodes are auto-generated from the product SKU when
 * omitted. The total stock is mirrored onto the product's aggregate so the sale
 * pool stays consistent (variant sales decrement both the variant and the
 * product).
 */
class VariantMatrixService
{
    /**
     * Shared validation rules for the size × colour matrix payload. Used by both
     * the Garments and Retail controllers so the two verticals can never drift.
     *
     * @return array<string,string>
     */
    public static function rules(): array
    {
        return [
            'sizes' => 'required|array|min:1|max:40',
            'sizes.*' => 'required|string|max:20',
            'colors' => 'required|array|min:1|max:40',
            'colors.*' => 'required|string|max:40',
            'cells' => 'required|array|min:1',
            'cells.*.size' => 'required|string|max:20',
            'cells.*.color' => 'required|string|max:40',
            'cells.*.stock' => 'required|integer|min:0',
            'cells.*.price' => 'nullable|numeric|min:0',
            'cells.*.purchase_price' => 'nullable|numeric|min:0',
            'cells.*.barcode' => 'nullable|string|max:64',
        ];
    }

    /**
     * @param  array{sizes:array<int,string>,colors:array<int,string>,cells:array<int,array<string,mixed>>}  $data
     * @return array{created:int,total_stock:int,variants:array<int,array<string,mixed>>}
     *
     * @throws ValidationException on a duplicate size/colour cell or barcode
     */
    public function create(Product $product, array $data, ?int $userId = null, ?int $branchId = null): array
    {
        $created = [];
        $totalStock = 0;

        $this->assertUniqueCells($product, $data['cells']);

        // Reserve the product's existing variant barcodes/SKUs so a second matrix
        // run never re-creates "890123-1" for a different cell (ambiguous lookup).
        $usedBarcodes = $product->variants()->whereNotNull('barcode')->pluck('barcode')->flip();
        $usedSkus = $product->variants()->whereNotNull('sku')->pluck('sku')->flip();

        DB::transaction(function () use ($data, $product, $userId, $branchId, &$created, &$totalStock, $usedBarcodes, $usedSkus) {
            foreach ($data['cells'] as $idx => $cell) {
                $size = $cell['size'];
                $color = $cell['color'];
                $stock = (int) $cell['stock'];
                $totalStock += $stock;

                $sku = $product->sku ? $this->nextSuffix($product->sku, $usedSkus) : null;
                $barcode = $cell['barcode'] ?? null;
                if (! $barcode && $product->barcode) {
                    $barcode = $this->nextSuffix($product->barcode, $usedBarcodes);
                }

                $variant = $product->variants()->create([
                    'name' => $color.' / '.$size,
                    'size' => $size,
                    'color' => $color,
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'price' => $cell['price'] ?? null,
                    'purchase_price' => $cell['purchase_price'] ?? null,
                    'stock_quantity' => $stock,
                    'is_active' => true,
                ]);
                $created[] = $variant;
            }

            // Mirror the total variant stock onto the product's aggregate pool so
            // variant sales (which decrement both) never desync the aggregate.
            if ($totalStock > 0) {
                $product->adjustStock($totalStock, 'restock', 'Variant matrix created', $userId, $branchId);
            }
        });

        return [
            'created' => count($created),
            'total_stock' => $totalStock,
            'variants' => collect($created)->map(fn ($v) => [
                'id' => $v->id, 'name' => $v->name, 'size' => $v->size, 'color' => $v->color,
                'sku' => $v->sku, 'barcode' => $v->barcode, 'price' => $v->price,
                'purchase_price' => $v->purchase_price, 'stock_quantity' => $v->stock_quantity,
            ])->values()->all(),
        ];
    }

    /**
     * The first free "base-N" code not already present in $used (existing
     * variants), so repeated matrix runs never produce a duplicate barcode/SKU.
     *
     * @param  \Illuminate\Support\Collection<int,mixed>  $used
     */
    private function nextSuffix(string $base, \Illuminate\Support\Collection $used): string
    {
        $n = 1;
        while ($used->has($base.'-'.$n)) {
            $n++;
        }
        $used->put($base.'-'.$n, true);

        return $base.'-'.$n;
    }

    /**
     * Reject duplicate size×colour cells and duplicate barcodes so the matrix
     * never creates two "Red / M" variants or two variants that scan to the
     * same barcode (ambiguous POS lookup).
     *
     * @param  array<int,array<string,mixed>>  $cells
     */
    private function assertUniqueCells(Product $product, array $cells): void
    {
        $seen = [];
        foreach ($cells as $cell) {
            $key = strtolower(trim((string) $cell['size'])).'|'.strtolower(trim((string) $cell['color']));
            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    'cells' => "Duplicate size/colour cell: {$cell['size']} / {$cell['color']}.",
                ]);
            }
            $seen[$key] = true;

            if (! empty($cell['barcode'])) {
                $dupeInPayload = collect($cells)->filter(fn ($c) => ($c['barcode'] ?? '') === $cell['barcode'])->count() > 1;
                $dupeInDb = $product->variants()->where('barcode', $cell['barcode'])->exists();
                if ($dupeInPayload || $dupeInDb) {
                    throw ValidationException::withMessages([
                        'barcode' => "Barcode \"{$cell['barcode']}\" is already in use for this product.",
                    ]);
                }
            }
        }
    }
}
