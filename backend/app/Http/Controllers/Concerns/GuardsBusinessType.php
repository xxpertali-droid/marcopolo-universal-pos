<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Customer;
use App\Models\Prescription;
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

    /**
     * Abort with 403 when a customer is explicitly tagged with another business
     * type. Untagged customers (a legacy/shared customer book, or a customer with
     * no order history yet) belong to every business — the safe-migration
     * behaviour. Called before creating or mutating a customer relationship so a
     * client under business A can never charge, accrue loyalty to, or refund a
     * customer owned by business B.
     */
    protected function assertCustomerInActiveBusiness(Customer $customer): void
    {
        if (! $this->belongsToActiveBusiness($customer->business_type)) {
            abort(403, 'This customer belongs to another business type.');
        }
    }

    /**
     * Whether a prescription belongs to the active business.
     *
     * A prescription's ownership is derived from its explicit business_type
     * column when that column carries a value (added by the additive migration
     * and set at creation). A NULL business_type — a legacy row created before
     * tagging, or a prescription whose medicines have no tag — falls back to
     * item-derived ownership: a prescription whose items all belong to the
     * active business is considered owned, and an untagged product in the items
     * is treated as belonging (safe migration).
     */
    protected function prescriptionBelongsToActiveBusiness(Prescription $prescription): bool
    {
        // Explicit column carrying a value (preferred): a prescription tagged
        // with another business type is foreign, regardless of its items.
        if (\Illuminate\Support\Facades\Schema::hasColumn('prescriptions', 'business_type')
            && $prescription->business_type !== null) {
            return $this->belongsToActiveBusiness($prescription->business_type);
        }

        $items = $prescription->items ?? [];
        if (empty($items)) {
            // No items to derive from — treat as untagged (belongs everywhere),
            // matching the safe-migration behaviour for an unowned record.
            return true;
        }

        foreach ($items as $item) {
            $type = Product::whereKey($item['product_id'] ?? null)->value('business_type');
            if (! $this->belongsToActiveBusiness($type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Abort with 403 when a prescription's items reference another business's
     * products (i.e. the prescription belongs to another business type).
     */
    protected function assertPrescriptionInActiveBusiness(Prescription $prescription): void
    {
        if (! $this->prescriptionBelongsToActiveBusiness($prescription)) {
            abort(403, 'This prescription belongs to another business type.');
        }
    }

    /**
     * Whether a doctor (by id) belongs to the active business type.
     *
     * A doctor carries an explicit business_type column; a NULL value is the
     * safe-migration "untagged belongs everywhere" case. Used to reject a
     * prescription that links another vertical's doctor (L3).
     */
    protected function doctorBelongsToActiveBusiness(int $doctorId): bool
    {
        $type = \App\Models\Doctor::whereKey($doctorId)->value('business_type');

        return $this->belongsToActiveBusiness($type);
    }

    /**
     * Reject a request whose line items reference products owned by another
     * business type (order / menu template / package / bundle / pricing lines).
     * Missing or empty product ids are skipped — the caller's validation rule
     * already decides whether the reference is required.
     */
    protected function assertItemsProductsInActiveBusiness(array $items, string $key = 'product_id'): void
    {
        foreach ($items as $item) {
            $productId = is_array($item) ? ($item[$key] ?? null) : null;
            if ($productId !== null && $productId !== '') {
                $this->assertProductIdInActiveBusiness((int) $productId);
            }
        }
    }

    /**
     * Reject a variant reference whose owning product belongs to another
     * business type (product_variants carries no business_type column).
     */
    protected function assertProductVariantInActiveBusiness(int $variantId): void
    {
        $productId = \App\Models\ProductVariant::whereKey($variantId)->value('product_id');
        if ($productId !== null) {
            $this->assertProductIdInActiveBusiness((int) $productId);
        }
    }

    /**
     * Reject a customer id explicitly tagged with another business type.
     * A null id is skipped (the reference is optional).
     */
    protected function assertCustomerIdInActiveBusiness(?int $customerId): void
    {
        if ($customerId === null) {
            return;
        }

        $customer = Customer::find($customerId);
        if ($customer) {
            $this->assertCustomerInActiveBusiness($customer);
        }
    }

    /**
     * Reject a supplier id explicitly tagged with another business type.
     * A null id is skipped (the reference is optional).
     */
    protected function assertSupplierIdInActiveBusiness(?int $supplierId): void
    {
        if ($supplierId === null) {
            return;
        }

        $type = \App\Models\Supplier::whereKey($supplierId)->value('business_type');
        if (! $this->belongsToActiveBusiness($type)) {
            abort(403, 'This supplier belongs to another business type.');
        }
    }

    /**
     * Reject a category id explicitly tagged with another business type.
     * A null id is skipped (the reference is optional).
     */
    protected function assertCategoryIdInActiveBusiness(?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        $type = \App\Models\Category::whereKey($categoryId)->value('business_type');
        if (! $this->belongsToActiveBusiness($type)) {
            abort(403, 'This category belongs to another business type.');
        }
    }
}
