<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Setting;
use App\Support\BusinessType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    /**
     * Business-specific product attributes (everything beyond the base fields).
     * Mirrors the frontend PRODUCT_ATTRIBUTES keys and the ProductController CSV
     * columns. A product may only carry the attributes relevant to the ACTIVE
     * business type; anything else is rejected (per-vertical isolation).
     */
    public const BUSINESS_ATTRIBUTE_KEYS = BusinessType::PRODUCT_ATTRIBUTE_KEYS;

    public function authorize(): bool
    {
        return true;
    }

    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator) {
                $activeType = Setting::activeBusinessType();
                $allowed = BusinessType::productAttributesFor($activeType);
                // `is_controlled` is a genuine medical field not surfaced by the
                // standard product form; allow it only for the medical vertical.
                if ($activeType === BusinessType::MEDICAL) {
                    $allowed[] = 'is_controlled';
                    $allowed[] = 'prescription_required';
                    // Pharmacy catalog metadata is medical-only.
                    $allowed = array_values(array_unique(array_merge($allowed, [
                        'generic_medicine_id', 'active_ingredient_id', 'dosage_form_id',
                        'medicine_strength', 'manufacturer', 'requires_cold_chain',
                        'storage_requirement', 'dosage_instructions', 'pack_size',
                    ])));
                }

                // Grocery-only catalog metadata. Always allowed for grocery; for
                // other verticals they stay rejected unless explicitly relevant.
                if ($activeType === BusinessType::GROCERY) {
                    $allowed = array_values(array_unique(array_merge($allowed, [
                        'plu', 'food_type', 'storage_type', 'shelf_life_days', 'batch_tracking',
                    ])));
                }

                // Bakery production metadata (shelf life, seasonal, semi-finished
                // goods, packaging, stage) is available to the bakery vertical.
                if ($activeType === BusinessType::BAKERY) {
                    $allowed = array_values(array_unique(array_merge($allowed, [
                        'shelf_life_days', 'is_seasonal', 'season_name',
                        'is_packaging', 'is_semi_finished', 'production_stage',
                    ])));
                }

                foreach (self::BUSINESS_ATTRIBUTE_KEYS as $key) {
                    // Only reject a field when it carries a real (non-default)
                    // value. Empty/null/omitted optional fields are allowed so
                    // a form that always sends its default state (e.g. a bare
                    // `min_order_qty: 0`, `loyalty_points: 0` or
                    // `is_weighable: false`) never trips a per-vertical error
                    // for a value the user never entered. Integer 0 and
                    // boolean false are the neutral defaults for qty/loyalty
                    // and boolean flags respectively.
                    $value = $this->input($key);
                    $isMeaningful = $this->filled($key) && $value !== 0 && $value !== '0' && $value !== false;
                    if ($isMeaningful && ! in_array($key, $allowed, true)) {
                        $validator->errors()->add(
                            $key,
                            "The {$key} field is not available for the {$activeType} business type."
                        );
                    }
                }
            },
        ];
    }

    public function rules(): array
    {
        $productId = $this->route('product') ? $this->route('product')->id : null;

        return [
            'category_id' => 'required|exists:categories,id',
            'brand_id' => 'nullable|integer|exists:brands,id',
            'unit_id' => 'nullable|integer|exists:units,id',
            'business_type' => 'nullable|string|in:retail,grocery,restaurant,bakery,medical,hotel,catering,wholesale,electronics,garments,general',
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', 'max:64', Rule::unique('products', 'sku')->ignore($productId)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products', 'barcode')->ignore($productId)],
            'plu' => 'nullable|string|max:32',
            'food_type' => 'nullable|in:fresh_produce,fruit,vegetable,meat,seafood,dairy,bakery,dry_goods,beverage,household,other',
            'storage_type' => 'nullable|in:ambient,chilled,frozen',
            'shelf_life_days' => 'nullable|integer|min:0|max:3650',
            'batch_tracking' => 'nullable|boolean',
            'is_seasonal' => 'nullable|boolean',
            'season_name' => 'nullable|string|max:80',
            'is_packaging' => 'nullable|boolean',
            'is_semi_finished' => 'nullable|boolean',
            'production_stage' => 'nullable|in:mixing,baking,cooling,finishing',
            'description' => 'nullable|string',
            // L1 (security-reviewer, 2026-12-15): a product image is set ONLY via
            // the upload endpoint (POST /products/{product}/image), which stores
            // the file under storage/app/public/products. Accepting a
            // client-supplied `image` string here would let a caller write an
            // arbitrary URL/path into the record. Dropped on create/update; the
            // image field remains in the schema for the upload path.
            'emoji' => 'nullable|string|max:8',
            'purchase_price' => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
            'min_order_qty' => 'nullable|integer|min:0',
            'is_weighable' => 'nullable|boolean',
            'weight_value' => 'nullable|numeric|min:0',
            'is_loose' => 'nullable|boolean',
            'tracks_stock' => 'nullable|boolean',
            // General vertical service billing (columns added 2026-12-31).
            'billing_type' => 'nullable|in:fixed,hourly,recurring',
            'service_duration_minutes' => 'nullable|integer|min:0|max:100000',
            'product_units' => 'nullable|array',
            'product_units.*.unit_id' => 'required|integer|exists:units,id',
            'product_units.*.conversion_factor' => 'required|numeric|gt:0',
            'product_units.*.price' => 'nullable|numeric|min:0',
            'product_units.*.is_default' => 'nullable|boolean',
            'perishable' => 'nullable|boolean',
            'generic_name' => 'nullable|string|max:255',
            'dosage_strength' => 'nullable|string|max:64',
            'is_controlled' => 'nullable|boolean',
            'prescription_required' => 'nullable|boolean',
            // Pharmacy catalog metadata (medical vertical only — enforced in after()).
            'generic_medicine_id' => 'nullable|integer|exists:generic_medicines,id',
            'active_ingredient_id' => 'nullable|integer|exists:active_ingredients,id',
            'dosage_form_id' => 'nullable|integer|exists:dosage_forms,id',
            'medicine_strength' => 'nullable|string|max:64',
            'manufacturer' => 'nullable|string|max:255',
            'requires_cold_chain' => 'nullable|boolean',
            'storage_requirement' => 'nullable|string|max:120',
            'dosage_instructions' => 'nullable|string|max:255',
            'pack_size' => 'nullable|string|max:64',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'loyalty_points' => 'nullable|integer|min:0',
            'stock_quantity' => 'required|numeric|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'expiry_date' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
