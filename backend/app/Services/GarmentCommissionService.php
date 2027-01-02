<?php

namespace App\Services;

use App\Models\GarmentCommissionRecord;
use App\Models\GarmentCommissionRule;
use App\Models\PosOrder;
use App\Models\Setting;

/**
 * Garments staff commission.
 *
 * A commission record is created once per sale line (idempotent on
 * pos_order_item_id + rule_id). The rule is matched most-specific first:
 * staff + category → staff → category → catch-all (both null).
 */
class GarmentCommissionService
{
    public function recordForOrder(PosOrder $order, ?int $userId = null): array
    {
        $records = [];
        $order->loadMissing('items.product');

        foreach ($order->items as $item) {
            $categoryId = $item->product?->category_id;
            $rule = $this->ruleFor((int) $order->user_id, $categoryId);
            if (! $rule) {
                continue;
            }

            $saleAmount = round((float) $item->line_total, 2);
            $commission = round(((float) $rule->flat_amount) + ($saleAmount * (float) $rule->rate_percent / 100), 2);
            if ($commission <= 0) {
                continue;
            }

            $records[] = GarmentCommissionRecord::firstOrCreate(
                ['pos_order_item_id' => $item->id, 'rule_id' => $rule->id],
                [
                    'business_type' => Setting::activeBusinessType(),
                    'staff_id' => $order->user_id,
                    'pos_order_id' => $order->id,
                    'product_id' => $item->product_id,
                    'sale_amount' => $saleAmount,
                    'commission_amount' => $commission,
                    'status' => 'pending',
                    'period' => ($order->created_at ?? now())->format('Y-m'),
                ]
            );
        }

        return $records;
    }

    /**
     * Resolve the most specific active rule for a staff member + category.
     */
    public function ruleFor(int $staffId, ?int $categoryId): ?GarmentCommissionRule
    {
        $rules = GarmentCommissionRule::where('is_active', true)
            ->where(Setting::activeBusinessScope())
            ->where(fn ($q) => $q->whereNull('staff_id')->orWhere('staff_id', $staffId))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhere('category_id', $categoryId))
            ->get();

        return $rules->sortByDesc(fn ($r) => ((int) $r->staff_id > 0 ? 2 : 0) + ((int) $r->category_id > 0 ? 1 : 0))->first();
    }
}
