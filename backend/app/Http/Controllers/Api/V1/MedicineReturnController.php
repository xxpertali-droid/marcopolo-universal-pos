<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\MedicineReturn;
use App\Models\MedicineReturnItem;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Patient medicine returns.
 *
 * A return of dispensed medicine is only RESTOCKED when the lot it came from is
 * still sellable (not expired, not recalled, not quarantined). An expired or
 * recalled lot is recorded as a write-off (`restocked = false`) so a returned
 * expired medicine can never re-enter sellable stock.
 *
 * The financial reversal of the sale itself (ledger, customer credit) is the
 * existing order-refund flow — a return records the physical goods and the
 * value, and the caller may then refund the order.
 */
class MedicineReturnController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $rows = MedicineReturn::query()
            ->where(Setting::activeBusinessScope())
            ->with(['items', 'order:id,order_number,total,status', 'patient:id,name', 'creator:id,name'])
            ->latest()
            ->paginate(min(max((int) $request->input('per_page', 20), 1), 100))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Medicine returns retrieved',
            'data' => [
                'items' => $rows->items(),
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'patient_id' => 'nullable|integer|exists:patients,id',
            'reason' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.product_batch_id' => 'nullable|integer|exists:product_batches,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.restock' => 'nullable|boolean',
        ]);

        $order = null;
        if (! empty($data['pos_order_id'])) {
            $order = PosOrder::find($data['pos_order_id']);
            if (! $order || ! $this->belongsToActiveBusiness($order->business_type)) {
                throw ValidationException::withMessages(['pos_order_id' => 'This order belongs to another business type.']);
            }
        }

        // A linked patient profile must belong to the active business.
        if (! empty($data['patient_id'])) {
            $patientType = \App\Models\Patient::whereKey($data['patient_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($patientType)) {
                throw ValidationException::withMessages(['patient_id' => 'This patient belongs to another business type.']);
            }
        }

        $return = DB::transaction(function () use ($data, $order, $request) {
            $return = MedicineReturn::create([
                'return_number' => 'MR-'.now()->format('Ymd').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                'pos_order_id' => $order?->id,
                'customer_id' => $data['customer_id'] ?? $order?->customer_id,
                'patient_id' => $data['patient_id'] ?? null,
                'reason' => $data['reason'] ?? null,
                'total' => 0,
                'status' => 'pending',
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            $total = 0.0;

            foreach ($data['items'] as $line) {
                $product = Product::find($line['product_id']);
                if (! $product || ! $this->belongsToActiveBusiness($product->business_type)) {
                    throw ValidationException::withMessages(['items' => 'A returned medicine belongs to another business type.']);
                }

                $qty = round((float) $line['quantity'], 3);
                $unit = isset($line['unit_price']) ? (float) $line['unit_price'] : (float) $product->selling_price;
                $lineTotal = round($qty * $unit, 2);
                $total += $lineTotal;

                $batch = ! empty($line['product_batch_id'])
                    ? ProductBatch::find($line['product_batch_id'])
                    : null;

                if ($batch && (int) $batch->product_id !== (int) $product->id) {
                    throw ValidationException::withMessages(['items' => 'The batch does not belong to this medicine.']);
                }

                // A returned item is only put back into sellable stock when the
                // lot is still sellable. Expired / recalled / quarantined lots
                // are recorded as a write-off (restocked = false).
                $canRestock = ($line['restock'] ?? true) && $batch && $batch->isSellable();

                MedicineReturnItem::create([
                    'medicine_return_id' => $return->id,
                    'product_id' => $product->id,
                    'product_batch_id' => $batch?->id,
                    'product_name' => $product->name,
                    'quantity' => $qty,
                    'unit_price' => $unit,
                    'line_total' => $lineTotal,
                    'restocked' => false,
                ]);

                if ($canRestock) {
                    $batch->quantity = round((float) $batch->quantity + $qty, 3);
                    $batch->save();
                    $product->adjustStock($qty, 'refund', 'Medicine return '.$return->return_number, $request->user()->id, $order?->branch_id);
                    MedicineReturnItem::where('medicine_return_id', $return->id)
                        ->where('product_batch_id', $batch->id)
                        ->latest('id')
                        ->limit(1)
                        ->update(['restocked' => true]);
                }
            }

            $return->update(['total' => round($total, 2)]);

            return $return;
        });

        return response()->json([
            'success' => true,
            'message' => 'Medicine return recorded',
            'data' => $return->load('items'),
        ], 201);
    }

    public function destroy(MedicineReturn $medicineReturn)
    {
        $this->assertInActiveBusiness($medicineReturn);
        $medicineReturn->delete();

        return response()->json(['success' => true, 'message' => 'Medicine return deleted']);
    }
}
