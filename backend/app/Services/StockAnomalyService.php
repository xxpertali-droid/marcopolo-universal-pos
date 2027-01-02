<?php

namespace App\Services;

use App\Models\Product;

/**
 * Detects unusual MANUAL stock adjustments so admins can spot errors, theft or
 * unauthorised write-offs. Only called from the manual adjustment endpoints
 * (not from sales, purchases, transfers or refunds, which are normal flows).
 *
 * A change is "unusual" when any of:
 *   - the magnitude is at least ANOMALY_MIN_UNITS units, OR
 *   - it moves at least ANOMALY_RATIO of the stock that was on hand, OR
 *   - it wipes the product out completely from at least ANOMALY_WIPE_MIN units.
 */
class StockAnomalyService
{
    public const ANOMALY_MIN_UNITS = 50;
    public const ANOMALY_RATIO = 0.5;
    public const ANOMALY_WIPE_MIN = 10;

    /**
     * True when the adjustment should raise an admin alert.
     */
    public static function isUnusual(float $before, float $after, float $change): bool
    {
        if ($change == 0.0) {
            return false;
        }

        $magnitude = abs($change);
        if ($magnitude >= self::ANOMALY_MIN_UNITS) {
            return true;
        }

        if ($before > 0 && ($magnitude / $before) >= self::ANOMALY_RATIO) {
            return true;
        }

        if ($change < 0 && $after <= 0 && $before >= self::ANOMALY_WIPE_MIN) {
            return true;
        }

        return false;
    }

    /**
     * Dispatch the alert event when the adjustment is unusual. Safe to call
     * after the stock change has been persisted.
     */
    public static function check(Product $product, float $before, float $after, string $type, ?string $reason = null, ?int $userId = null): bool
    {
        $change = round($after - $before, 3);

        if (! self::isUnusual($before, $after, $change)) {
            return false;
        }

        \App\Events\UnusualStockAdjustment::dispatch($product, $before, $after, $change, $type, $reason, $userId);

        return true;
    }
}
