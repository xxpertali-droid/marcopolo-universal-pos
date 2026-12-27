<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\BarcodeEngine;
use Illuminate\Http\Request;

/**
 * Universal Barcode & Scanner Engine endpoints.
 *
 * A single scanner service every module calls: POS checkout, stock receiving,
 * stock counts, transfers, returns, purchase orders, warehouses, dispatch.
 * The barcode is resolved server-side (variant-specific codes win over the
 * parent product), business-type isolation is enforced, and an unknown code
 * returns `found: false` with the detected format so the UI can offer an
 * authorized "create product" workflow.
 *
 * Cashiers and admins may scan; the mutation endpoints they reach are still
 * gated by their own role/module middleware.
 */
class BarcodeController extends Controller
{
    public function __construct(
        private readonly BarcodeEngine $engine,
    ) {}

    /**
     * Resolve a scanned barcode to a product (or variant) or an unknown result.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:128',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $result = $this->engine->resolve($data['code'], $data['branch_id'] ?? $request->user()?->branch_id);

        if (! $result['found']) {
            return response()->json([
                'success' => true,
                'message' => 'Barcode not found',
                'data' => [
                    'found' => false,
                    'barcode' => $result['barcode'],
                    'format' => $result['format'],
                ],
            ]);
        }

        $product = $result['product'];

        return response()->json([
            'success' => true,
            'message' => 'Barcode resolved',
            'data' => [
                'found' => true,
                'via' => $result['via'],
                'barcode' => $result['barcode'],
                'format' => $this->engine->detectFormat($result['barcode']),
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'selling_price' => $product->selling_price,
                    'available_stock' => $product->available_stock,
                    'is_active' => $product->is_active,
                    'tracks_stock' => $product->tracksStock(),
                ],
                'variant' => $result['variant'] ? [
                    'id' => $result['variant']->id,
                    'name' => $result['variant']->name,
                    'sku' => $result['variant']->sku,
                    'barcode' => $result['variant']->barcode,
                    'price' => $result['variant']->price,
                    'stock_quantity' => $result['variant']->stock_quantity,
                ] : null,
                'unit_price' => (float) $result['unit_price'],
                'name' => $result['name'],
            ],
        ]);
    }

    /**
     * Detect the format of a barcode without resolving it (label printing,
     * inventory verification, scanner calibration).
     */
    public function detect(Request $request)
    {
        $data = $request->validate(['code' => 'required|string|max:128']);

        return response()->json([
            'success' => true,
            'message' => 'Barcode format detected',
            'data' => [
                'code' => $this->engine->normalize($data['code']),
                'format' => $this->engine->detectFormat($data['code']),
                'valid_ean' => $this->engine->isValidEan($data['code']),
            ],
        ]);
    }
}
