<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;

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

    /**
     * Abort with 403 when an Eloquent record (resolved by route-model binding or
     * otherwise) does not belong to the currently active business type.
     *
     * Call this at the top of every single-record route (show/update/destroy/
     * status/convert/seat/cancel/noShow/refund/advance/...) so an authenticated
     * user scoped to one vertical can never read, mutate or delete a record that
     * belongs to another vertical by guessing an ID. The record is treated as
     * belonging when its business_type is NULL (legacy, safe-migration) — only a
     * record EXPLICITLY tagged with a different type is rejected.
     */
    protected function assertInActiveBusiness(Model $model): void
    {
        if (! $this->belongsToActiveBusiness($model->business_type)) {
            abort(403, 'This record belongs to another business type.');
        }
    }
}
