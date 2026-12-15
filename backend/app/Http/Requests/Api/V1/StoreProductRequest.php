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
                }

                foreach (self::BUSINESS_ATTRIBUTE_KEYS as $key) {
                    if ($this->has($key) && ! in_array($key, $allowed, true)) {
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
            'description' => 'nullable|string',
            'image' => 'nullable|string|max:2048',
            'emoji' => 'nullable|string|max:8',
            'purchase_price' => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
            'min_order_qty' => 'nullable|integer|min:0',
            'is_weighable' => 'nullable|boolean',
            'weight_value' => 'nullable|numeric|min:0',
            'is_loose' => 'nullable|boolean',
            'tracks_stock' => 'nullable|boolean',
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
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'loyalty_points' => 'nullable|integer|min:0',
            'stock_quantity' => 'required|integer|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'expiry_date' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
