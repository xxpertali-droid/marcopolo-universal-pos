<?php

namespace App\Services\Grocery;

use App\Models\PosOrderItem;
use App\Models\PosOrderItemBatch;
use App\Models\Product;
use App\Models\ProductBatch;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * FEFO (First-Expired, First-Out) batch stock engine.
 *
 * Batch-tracked products are managed strictly by lot: a sale consumes the
 * earliest-expiring non-recalled lots first, an expired lot is never sold, and
 * every split is recorded on the order line so a refund can restore the exact
 * lots. All arithmetic is fractional (kg / g / L / ml supported).
 */
class FefoBatchService
{
    /**
     * Load sellable, in-stock batches for a set of products, FEFO-ordered.
     *
     * @param array<int> $productIds
     * @return Collection<int, Collection<int, ProductBatch>>
     */
    public function sellablePool(array $productIds): Collection
    {
        return ProductBatch::whereIn('product_id', $productIds)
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
    }

    /**
     * Product ids that have any in-stock batch row (i.e. are lot-managed).
     *
     * @param array<int> $productIds
     * @return Collection<int, int>
     */
    public function batchTrackedProductIds(array $productIds): Collection
    {
        return ProductBatch::whereIn('product_id', $productIds)
            ->where('quantity', '>', 0)
            ->distinct()
            ->pluck('product_id');
    }

    /**
     * Consume `$quantity` base units from the product's FEFO pool.
     *
     * @param Collection<int, ProductBatch> $pool
     * @return array<int, array{batch_id:int, quantity:float}> allocations
     */
    public function consume(Product $product, float $quantity, Collection $pool): array
    {
        $remaining = round($quantity, 3);
        $allocations = [];

        foreach ($pool as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $available = round((float) $batch->quantity, 3);
            if ($available <= 0) {
                continue;
            }
            $take = min($remaining, $available);
            if ($take <= 0) {
                continue;
            }

            $batch->quantity = round($available - $take, 3);
            $batch->save();

            $allocations[] = ['batch_id' => (int) $batch->id, 'quantity' => round($take, 3)];
            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'items' => "Insufficient NON-EXPIRED stock for \"{$product->name}\" — {$remaining} unit(s) are in an expired batch and cannot be sold.",
            ]);
        }

        return $allocations;
    }

    /**
     * Persist the batch allocations on an order line.
     *
     * @param array<int, array{batch_id:int, quantity:float}> $allocations
     */
    public function recordAllocations(PosOrderItem $item, array $allocations): void
    {
        $item->batch_id = $allocations[0]['batch_id'] ?? null;
        $item->save();

        foreach ($allocations as $allocation) {
            PosOrderItemBatch::create([
                'pos_order_item_id' => $item->id,
                'product_batch_id' => $allocation['batch_id'],
                'quantity' => $allocation['quantity'],
            ]);
        }
    }

    /**
     * Restore a refunded line to the exact batches it was sold from.
     */
    public function restoreForRefund(PosOrderItem $item): void
    {
        $rows = $item->batches ?? collect();
        if ($rows->isEmpty()) {
            // Legacy line: fall back to the single batch_id column when present.
            if ($item->batch_id) {
                $batch = ProductBatch::find($item->batch_id);
                if ($batch) {
                    $batch->quantity = round((float) $batch->quantity + (float) $item->quantity, 3);
                    $batch->save();
                }
            }

            return;
        }

        foreach ($rows as $row) {
            $batch = ProductBatch::find($row->product_batch_id);
            if ($batch) {
                $batch->quantity = round((float) $batch->quantity + (float) $row->quantity, 3);
                $batch->save();
            }
        }
    }

    /**
     * Deduct a fractional quantity from a product's batches (wastage / damage /
     * stock-count correction). Uses the product's own FEFO order and refuses to
     * go negative. Returns the per-batch deductions.
     *
     * @return array<int, array{batch_id:int, quantity:float}>
     */
    public function deductFromBatches(Product $product, float $quantity, ?int $preferredBatchId = null): array
    {
        $remaining = round($quantity, 3);
        $deductions = [];

        $query = ProductBatch::where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->whereNull('recalled_at')
            ->whereNull('quarantined_at')
            ->when($preferredBatchId, fn ($q) => $q->where('id', $preferredBatchId))
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->orderBy('id');

        foreach ($query->get() as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $available = round((float) $batch->quantity, 3);
            $take = min($remaining, $available);
            if ($take <= 0) {
                continue;
            }
            $batch->quantity = round($available - $take, 3);
            $batch->save();
            $deductions[] = ['batch_id' => (int) $batch->id, 'quantity' => round($take, 3)];
            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'quantity' => "Only " . round($quantity - $remaining, 3) . " unit(s) available in batches for \"{$product->name}\".",
            ]);
        }

        return $deductions;
    }
}
