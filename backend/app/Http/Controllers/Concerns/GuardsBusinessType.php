<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Product;
use App\Models\Setting;

/**
 * Shared guard for business-type ownership of a product reference.
 *
 * Every controller that resolves a product (directly, by route binding, or from
 * a whereIn) rejects it with 403 when the product does not belong to the
 * currently active business type. This prevents a client from reaching another
 * business's products by manipulating an ID, URL or request body.
 */
trait GuardsBusinessType
{
    /**
     * Whether a record belongs to the currently active business type.
     *
     * A NULL business_type (a legacy record created before tagging) is treated
     * as belonging — the documented "safe migration" behaviour that never hides
     * existing data. Only a record EXPLICITLY tagged with a different type is
     * treated as foreign. Production data is fully tagged by the adoption
     * migration, so in practice every record carries a real business_type.
     */
    protected function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }

    protected function assertProductInActiveBusiness(Product $product): void
    {
        if (! $this->belongsToActiveBusiness($product->business_type)) {
            abort(403, 'This product belongs to another business type.');
        }
    }

    protected function assertProductIdInActiveBusiness(int $productId): void
    {
        $type = Product::whereKey($productId)->value('business_type');

        if (! $this->belongsToActiveBusiness($type)) {
            abort(403, 'This product belongs to another business type.');
        }
    }
}
