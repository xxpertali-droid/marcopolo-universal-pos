<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
            'product_units' => 'nullable|array',
            'product_units.*.unit_id' => 'required|integer|exists:units,id',
            'product_units.*.conversion_factor' => 'required|numeric|gt:0',
            'product_units.*.price' => 'nullable|numeric|min:0',
            'product_units.*.is_default' => 'nullable|boolean',
            'perishable' => 'nullable|boolean',
            'generic_name' => 'nullable|string|max:255',
            'dosage_strength' => 'nullable|string|max:64',
            'is_controlled' => 'nullable|boolean',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'loyalty_points' => 'nullable|integer|min:0',
            'stock_quantity' => 'required|integer|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'expiry_date' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
