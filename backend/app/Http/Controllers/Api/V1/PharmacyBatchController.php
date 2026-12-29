<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\StockRecall;
use App\Models\TemperatureRecord;
use App\Support\BusinessType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pharmacy batch operations beyond basic CRUD: quarantine / release, cold-chain
 * temperature logging, batch recall notices (group recall) and batch
 * traceability. All operations are business-scoped and additive.
 */
class PharmacyBatchController extends Controller
{
    use GuardsBusinessType;

    /**
     * Quarantine a lot (cold-chain excursion, quality hold). A quarantined lot
     * is excluded from the FEFO pool and its units leave aggregate stock — the
     * same safety guarantee as a recall, but reversible without a recall.
     */
    public function quarantine(Request $request, ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);

        if ($batch->isQuarantined()) {
            return $this->ok($batch->fresh(), 'Batch is already quarantined');
        }

        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        $remaining = round((float) $batch->quantity, 3);

        DB::transaction(function () use ($batch, $remaining, $data, $request) {
            $batch->update([
                'quarantined_at' => now(),
                'quarantine_reason' => $data['reason'] ?? null,
                'quantity' => 0,
            ]);

            if ($remaining > 0 && $batch->product) {
                $batch->product->adjustStock(-$remaining, 'adjustment', 'Batch quarantined '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
            }
        });

        return $this->ok($batch->fresh(), 'Batch quarantined — units held out of sellable stock');
    }

    /**
     * Release a quarantined lot back into the sellable pool.
     */
    public function release(Request $request, ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);

        if (! $batch->isQuarantined()) {
            return $this->ok($batch->fresh(), 'Batch is not quarantined');
        }

        $data = $request->validate(['quantity' => 'required|numeric|min:0.001']);
        $qty = round((float) $data['quantity'], 3);

        DB::transaction(function () use ($batch, $qty, $request) {
            $batch->update([
                'quarantined_at' => null,
                'quarantine_reason' => null,
                'quantity' => $qty,
            ]);

            if ($batch->product) {
                $batch->product->adjustStock($qty, 'restock', 'Batch quarantine released '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
            }
        });

        return $this->ok($batch->fresh(), 'Batch quarantine released');
    }

    /**
     * Record a cold-chain temperature reading. An out-of-range reading is
     * flagged (`in_range = false`) and, when it is tied to a batch, that batch
     * is quarantined so a cold-chain excursion never keeps selling.
     */
    public function recordTemperature(Request $request)
    {
        $data = $request->validate([
            'location' => 'nullable|string|max:120',
            'temperature' => 'required|numeric|between:-100,200',
            'min_allowed' => 'nullable|numeric|between:-100,200',
            'max_allowed' => 'nullable|numeric|between:-100,200',
            'note' => 'nullable|string|max:500',
            'product_batch_id' => 'nullable|integer|exists:product_batches,id',
            'recorded_at' => 'nullable|date',
        ]);

        $inRange = true;
        if (isset($data['min_allowed']) && (float) $data['temperature'] < (float) $data['min_allowed']) {
            $inRange = false;
        }
        if (isset($data['max_allowed']) && (float) $data['temperature'] > (float) $data['max_allowed']) {
            $inRange = false;
        }

        $record = TemperatureRecord::create([
            'location' => $data['location'] ?? null,
            'temperature' => $data['temperature'],
            'min_allowed' => $data['min_allowed'] ?? null,
            'max_allowed' => $data['max_allowed'] ?? null,
            'in_range' => $inRange,
            'note' => $data['note'] ?? null,
            'product_batch_id' => $data['product_batch_id'] ?? null,
            'recorded_by' => $request->user()->id,
            'recorded_at' => $data['recorded_at'] ?? now(),
            'business_type' => Setting::activeBusinessType(),
        ]);

        $quarantined = null;
        if (! $inRange && ! empty($data['product_batch_id'])) {
            $batch = ProductBatch::find($data['product_batch_id']);
            // Ownership: a temperature excursion may only quarantine a lot of a
            // product that belongs to the ACTIVE business type — a client from
            // another vertical can never quarantine a foreign lot by guessing its
            // ID (the batch is also removed from stock below).
            if ($batch && ! $this->belongsToActiveBusiness($batch->product?->business_type)) {
                throw ValidationException::withMessages([
                    'product_batch_id' => 'This batch belongs to another business type.',
                ]);
            }
            if ($batch && ! $batch->isQuarantined() && ! $batch->isRecalled()) {
                $remaining = round((float) $batch->quantity, 3);
                DB::transaction(function () use ($batch, $remaining, $request) {
                    $batch->update([
                        'quarantined_at' => now(),
                        'quarantine_reason' => 'Cold-chain temperature excursion',
                        'quantity' => 0,
                    ]);
                    if ($remaining > 0 && $batch->product) {
                        $batch->product->adjustStock(-$remaining, 'adjustment', 'Cold-chain quarantine '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
                    }
                });
                $quarantined = $batch->id;
            }
        }

        return response()->json([
            'success' => true,
            'message' => $inRange ? 'Temperature recorded' : 'Temperature out of range — batch quarantined',
            'data' => [
                'record' => $record,
                'quarantined_batch_id' => $quarantined,
            ],
        ], 201);
    }

    public function temperatures(Request $request)
    {
        $rows = TemperatureRecord::query()
            ->where(Setting::activeBusinessScope())
            ->when($request->filled('from'), fn ($q) => $q->whereDate('recorded_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('recorded_at', '<=', $request->input('to')))
            ->when($request->boolean('out_of_range'), fn ($q) => $q->where('in_range', false))
            ->with('batch:id,batch_number,expiry_date', 'recorder:id,name')
            ->latest('recorded_at')
            ->limit(200)
            ->get();

        return $this->ok($rows, 'Temperature records retrieved');
    }

    /**
     * Batch traceability: every movement of a lot — purchase receipt, sales,
     * returns, adjustments, recalls — assembled from the linked records.
     */
    public function trace(ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);

        $batch->load('product:id,name,generic_name,dosage_strength', 'supplier:id,name');

        $sales = \App\Models\PosOrderItemBatch::where('product_batch_id', $batch->id)
            ->with(['item.order:id,order_number,status,created_at'])
            ->get()
            ->map(fn ($row) => [
                'type' => 'sale',
                'order_id' => $row->item?->order?->id,
                'order_number' => $row->item?->order?->order_number,
                'quantity' => (float) $row->quantity,
                'at' => $row->item?->order?->created_at,
                'status' => $row->item?->order?->status,
            ]);

        $adjustments = \App\Models\StockAdjustment::where('product_id', $batch->product_id)
            ->where('reason', 'like', '%'.($batch->batch_number ?? '#'.$batch->id).'%')
            ->get()
            ->map(fn ($a) => [
                'type' => $a->type,
                'quantity' => (float) $a->quantity_change,
                'reason' => $a->reason,
                'at' => $a->created_at,
            ]);

        $temperatures = TemperatureRecord::where('product_batch_id', $batch->id)->latest('recorded_at')->get()
            ->map(fn ($t) => [
                'type' => 'temperature',
                'temperature' => (float) $t->temperature,
                'in_range' => (bool) $t->in_range,
                'at' => $t->recorded_at,
            ]);

        return $this->ok([
            'batch' => $batch,
            'movements' => $sales->concat($adjustments)->concat($temperatures)->sortByDesc('at')->values(),
        ], 'Batch traceability retrieved');
    }

    /**
     * Batch recall notice: create a recall and recall every listed lot in one
     * action (each lot is quarantined and removed from stock).
     */
    public function createRecall(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'reason' => 'nullable|string|max:2000',
            'source' => 'nullable|string|max:120',
            'batch_ids' => 'required|array|min:1',
            'batch_ids.*' => 'integer|exists:product_batches,id',
        ]);

        $recall = DB::transaction(function () use ($data, $request) {
            $recall = StockRecall::create([
                'recall_number' => 'RC-'.now()->format('Ymd').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                'title' => $data['title'],
                'reason' => $data['reason'] ?? null,
                'source' => $data['source'] ?? null,
                'status' => 'open',
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['batch_ids'] as $batchId) {
                $batch = ProductBatch::find($batchId);
                if (! $batch || ! $this->belongsToActiveBusiness($batch->product?->business_type)) {
                    continue;
                }
                $remaining = round((float) $batch->quantity, 3);
                $batch->update([
                    'recalled_at' => now(),
                    'recall_reason' => $data['title'],
                    'recall_notice_id' => $recall->id,
                    'quantity' => 0,
                ]);
                if ($remaining > 0 && $batch->product) {
                    $batch->product->adjustStock(-$remaining, 'adjustment', 'Batch recall '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
                }
            }

            return $recall;
        });

        return $this->ok($recall->load('batches.product:id,name'), 'Recall notice created — affected lots recalled', 201);
    }

    public function recalls(Request $request)
    {
        $rows = StockRecall::query()
            ->where(Setting::activeBusinessScope())
            ->withCount('batches')
            ->with('creator:id,name')
            ->latest()
            ->get();

        return $this->ok($rows, 'Stock recalls retrieved');
    }

    public function resolveRecall(StockRecall $recall)
    {
        $this->assertInActiveBusiness($recall);
        $recall->update(['status' => 'resolved', 'resolved_at' => now()]);

        return $this->ok($recall->fresh(), 'Recall notice resolved');
    }

    private function ok($data, string $message, int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
