<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSerial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSerialController extends Controller
{
    use GuardsBusinessType;

    public function index(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        return response()->json([
            'success' => true,
            'message' => 'Serials retrieved',
            'data' => $product->serials()->orderBy('serial_number')->get(),
        ]);
    }

    /**
     * Add one or more serial numbers to a product's stock. Accepts a single
     * `serial_number` or an array `serial_numbers[]` (bulk). Each new serial
     * increments the product's stock.
     */
    public function store(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);
        $request->validate([
            'serial_number' => 'nullable|string|max:128|unique:product_serials,serial_number',
            'serial_numbers' => 'nullable|array|max:500',
            'serial_numbers.*' => 'string|max:128',
        ]);

        $serials = $request->input('serial_numbers');
        if (is_array($serials) && count($serials) > 0) {
            $existing = ProductSerial::whereIn('serial_number', $serials)->pluck('serial_number')->flip();
            $created = 0;
            $errors = [];

            // Serial rows + stock movement commit together — never leave a
            // serial registered without its matching stock adjustment.
            DB::transaction(function () use ($serials, $existing, &$created, &$errors, $product, $request) {
                foreach ($serials as $s) {
                    $s = trim((string) $s);
                    if ($s === '' || isset($existing[$s])) {
                        $errors[] = "Serial \"{$s}\" already exists or is empty";
                        continue;
                    }
                    $serial = $product->serials()->create(['serial_number' => $s, 'status' => ProductSerial::IN_STOCK]);
                    if (\App\Models\Setting::activeBusinessType() === 'electronics') {
                        app(\App\Services\Electronics\DeviceLifecycleService::class)->record(
                            $serial,
                            'registered',
                            'Serial added in bulk to product '.$product->name,
                            [],
                            $request->user()?->id
                        );
                    }
                    $existing[$s] = true;
                    $created++;
                }
                if ($created > 0) {
                    $product->adjustStock($created, 'restock', 'Serials added', $request->user()->id, $request->user()->branch_id);
                }
            });

            return response()->json([
                'success' => true,
                'message' => "{$created} serial(s) added".(count($errors) ? ', '.count($errors).' skipped' : ''),
                'data' => ['created' => $created, 'errors' => array_slice($errors, 0, 50)],
            ], $created > 0 ? 201 : 422);
        }

        $data = $request->validate([
            'serial_number' => 'required|string|max:128|unique:product_serials,serial_number',
        ]);

        $serial = DB::transaction(function () use ($product, $data, $request) {
            $serial = $product->serials()->create(['serial_number' => $data['serial_number'], 'status' => ProductSerial::IN_STOCK]);
            if (\App\Models\Setting::activeBusinessType() === 'electronics') {
                app(\App\Services\Electronics\DeviceLifecycleService::class)->record(
                    $serial,
                    'registered',
                    'Serial added to product '.$product->name,
                    [],
                    $request->user()?->id
                );
            }
            $product->adjustStock(1, 'restock', 'Serial added', $request->user()->id, $request->user()->branch_id);

            return $serial;
        });

        return response()->json([
            'success' => true,
            'message' => 'Serial added',
            'data' => $serial,
        ], 201);
    }

    public function destroy(ProductSerial $serial)
    {
        // Ownership: only the active business's serial/product may be removed.
        if ($serial->product) {
            $this->assertProductInActiveBusiness($serial->product);
        }

        if ($serial->status !== ProductSerial::IN_STOCK) {
            return response()->json([
                'success' => false,
                'message' => 'Only in-stock serials can be removed.',
            ], 409);
        }
        $product = $serial->product;

        DB::transaction(function () use ($serial, $product) {
            $serial->delete();
            if ($product) {
                $product->adjustStock(-1, 'adjustment', 'Serial removed', null, null);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Serial removed',
        ]);
    }
}
