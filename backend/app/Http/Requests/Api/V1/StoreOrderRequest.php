<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            // M6 (security-reviewer, 2026-12-15): cap quantity/weight so a
            // malformed client cannot post an absurd total that inflates loyalty,
            // AR and stock deductions. 1,000,000 is far beyond any real sale.
            'items.*.quantity' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight' => 'nullable|numeric|gt:0|max:1000000',
            'items.*.weight_unit' => 'nullable|string|max:16',
            'items.*.fixed_price' => 'nullable|numeric|min:0',
            'items.*.product_unit_id' => 'nullable|integer|exists:product_units,id',
            'items.*.serial_numbers' => 'nullable|array',
            'items.*.serial_numbers.*' => 'string|max:128',
            // Restaurant: menu modifiers chosen on a line (add-ons).
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|gt:0',
            'payment_method' => 'nullable|in:card,cash,mobile,mobile_wallet,credit,partial,bank_transfer,easypaisa,jazzcash,room',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'paid_amount' => 'nullable|numeric|min:0',
            // Pharmacy: prescription dispensed by this sale + the patient/prescriber
            // identity required when a controlled/narcotic drug is on the order.
            'prescription_id' => 'nullable|integer|exists:prescriptions,id',
            'patient_name' => 'nullable|string|max:150',
            'patient_phone' => 'nullable|string|max:40',
            'patient_age' => 'nullable|integer|min:0|max:150',
            'patient_id_no' => 'nullable|string|max:64',
            'doctor_name' => 'nullable|string|max:150',
            'pharmacist_id' => 'nullable|integer|exists:users,id',
            'insurance_provider_id' => 'nullable|integer|exists:insurance_providers,id',
            'policy_number' => 'nullable|string|max:80',
            'discount' => 'nullable|numeric|min:0',
            'redeem_points' => 'nullable|integer|min:0',
            'client_ref' => 'nullable|string|max:64',
            'payments' => 'nullable|array',
            'payments.*.method_code' => 'nullable|string|max:50',
            'payments.*.method_id' => 'nullable|integer|exists:payment_methods,id',
            'payments.*.amount' => 'required|numeric|gt:0',
            'payments.*.change' => 'nullable|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:120',
            // Restaurant: order type + table/waiter/service/delivery fields.
            'order_type' => 'nullable|in:dine_in,takeaway,delivery',
            'restaurant_table_id' => 'nullable|integer|exists:restaurant_tables,id',
            'waiter_id' => 'nullable|integer|exists:users,id',
            'guests_count' => 'nullable|integer|min:1',
            'service_charge_rate' => 'nullable|numeric|min:0|max:100',
            'kitchen_station_id' => 'nullable|integer|exists:kitchen_stations,id',
            'delivery_charge' => 'nullable|numeric|min:0',
            'delivery_address' => 'nullable|string|max:1000',
            'delivery_phone' => 'nullable|string|max:30',
            'delivery_customer_name' => 'nullable|string|max:150',
            'delivery_source' => 'nullable|string|max:30',
            'delivery_note' => 'nullable|string|max:1000',
            // Restaurant: deals/combos sold on the order.
            'deals' => 'nullable|array',
            'deals.*.deal_id' => 'required|integer|exists:deals,id',
            'deals.*.quantity' => 'nullable|numeric|gt:0',
            // Grocery: fixed-price bundles sold on the order.
            'bundles' => 'nullable|array',
            'bundles.*.bundle_id' => 'required|integer|exists:grocery_bundles,id',
            'bundles.*.quantity' => 'nullable|numeric|gt:0',
        ];
    }
}
