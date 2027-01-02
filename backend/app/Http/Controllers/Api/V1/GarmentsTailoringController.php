<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CustomerMeasurementProfile;
use App\Models\GarmentAlteration;
use App\Models\GarmentCustomOrder;
use App\Models\GarmentOrderPayment;
use App\Models\Setting;
use App\Models\TailoringOrder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Garments tailoring: customer measurement profiles, custom garment orders,
 * alterations and the advance / remaining payment ledger.
 */
class GarmentsTailoringController extends Controller
{
    use GuardsBusinessType;

    // ---- Measurement profiles ------------------------------------------------

    public function measurementProfiles(Request $request)
    {
        $query = CustomerMeasurementProfile::query()->latest();
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        return response()->json(['success' => true, 'message' => 'Measurement profiles retrieved', 'data' => $query->limit(300)->get()]);
    }

    public function storeMeasurementProfile(Request $request)
    {
        $data = $this->validateProfile($request);
        $data['business_type'] = Setting::activeBusinessType();
        $data['created_by'] = $request->user()->id;

        $profile = CustomerMeasurementProfile::create($data);
        $this->normaliseDefaultProfile($profile);

        return response()->json(['success' => true, 'message' => 'Measurement profile saved', 'data' => $profile->fresh()], 201);
    }

    public function updateMeasurementProfile(Request $request, CustomerMeasurementProfile $profile)
    {
        $this->assertInActiveBusiness($profile);
        $profile->update($this->validateProfile($request, true));
        $this->normaliseDefaultProfile($profile);

        return response()->json(['success' => true, 'message' => 'Measurement profile updated', 'data' => $profile->fresh()]);
    }

    public function destroyMeasurementProfile(CustomerMeasurementProfile $profile)
    {
        $this->assertInActiveBusiness($profile);
        $profile->delete();

        return response()->json(['success' => true, 'message' => 'Measurement profile removed']);
    }

    // ---- Custom garment orders -----------------------------------------------

    public function customOrders(Request $request)
    {
        $query = GarmentCustomOrder::with('customer:id,name,phone', 'style:id,name', 'fabric:id,name')
            ->where(Setting::activeBusinessScope());
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json(['success' => true, 'message' => 'Custom orders retrieved', 'data' => $query->latest()->limit(300)->get()]);
    }

    public function storeCustomOrder(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'style_id' => 'nullable|integer|exists:garment_styles,id',
            'fabric_id' => 'nullable|integer|exists:garment_fabrics,id',
            'measurement_profile_id' => 'nullable|integer|exists:customer_measurement_profiles,id',
            'measurements' => 'nullable|array',
            'design_instructions' => 'nullable|string|max:2000',
            'quantity' => 'nullable|integer|min:1|max:500',
            'unit_price' => 'required|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'delivery_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        // A measurement profile supplies the measurements unless the order
        // carries its own copy (so later profile edits never rewrite history).
        if (empty($data['measurements']) && ! empty($data['measurement_profile_id'])) {
            $profile = CustomerMeasurementProfile::find($data['measurement_profile_id']);
            if ($profile) {
                $this->assertInActiveBusiness($profile);
                $data['measurements'] = $profile->measurements;
            }
        }

        $quantity = (int) ($data['quantity'] ?? 1);
        $total = round((float) $data['unit_price'] * $quantity, 2);

        $order = GarmentCustomOrder::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'order_number' => $this->nextNumber('CGO', GarmentCustomOrder::class, 'order_number'),
            'quantity' => $quantity,
            'total' => $total,
            'advance_paid' => $data['advance_paid'] ?? 0,
            'status' => 'received',
            'created_by' => $request->user()->id,
        ]));
        $order->recomputeBalance();

        if ((float) $order->advance_paid > 0) {
            $this->recordPayment('custom', $order->id, (float) $order->advance_paid, $request->user()->id, 'Advance on creation');
        }

        return response()->json(['success' => true, 'message' => 'Custom order created', 'data' => $order->fresh()], 201);
    }

    public function customOrderStatus(Request $request, GarmentCustomOrder $customOrder)
    {
        $this->assertInActiveBusiness($customOrder);
        $data = $request->validate(['status' => ['required', Rule::in(GarmentCustomOrder::STATUSES)]]);
        $customOrder->update(['status' => $data['status']]);

        return response()->json(['success' => true, 'message' => 'Custom order status updated', 'data' => $customOrder->fresh()]);
    }

    public function customOrderPayment(Request $request, GarmentCustomOrder $customOrder)
    {
        $this->assertInActiveBusiness($customOrder);
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:255',
        ]);

        $customOrder->advance_paid = round((float) $customOrder->advance_paid + (float) $data['amount'], 2);
        $customOrder->recomputeBalance();
        $this->recordPayment('custom', $customOrder->id, (float) $data['amount'], $request->user()->id, $data['method'] ?? 'cash', $data['notes'] ?? null);

        return response()->json(['success' => true, 'message' => 'Payment recorded', 'data' => $customOrder->fresh()]);
    }

    // ---- Alterations ---------------------------------------------------------

    public function alterations(Request $request)
    {
        $query = GarmentAlteration::with('customer:id,name,phone')
            ->where(Setting::activeBusinessScope());
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        return response()->json(['success' => true, 'message' => 'Alterations retrieved', 'data' => $query->latest()->limit(300)->get()]);
    }

    public function storeAlteration(Request $request)
    {
        $data = $request->validate([
            'tailoring_order_id' => 'nullable|integer|exists:tailoring_orders,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'garment_description' => 'nullable|string|max:500',
            'alteration_type' => 'nullable|string|max:80',
            'charges' => 'nullable|numeric|min:0',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        if (! empty($data['tailoring_order_id'])) {
            $this->assertInActiveBusiness(TailoringOrder::findOrFail($data['tailoring_order_id']));
        }

        $alteration = GarmentAlteration::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'order_number' => $this->nextNumber('ALT', GarmentAlteration::class, 'order_number'),
            'charges' => $data['charges'] ?? 0,
            'status' => 'received',
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['success' => true, 'message' => 'Alteration recorded', 'data' => $alteration->fresh()], 201);
    }

    public function alterationStatus(Request $request, GarmentAlteration $alteration)
    {
        $this->assertInActiveBusiness($alteration);
        $data = $request->validate(['status' => ['required', Rule::in(GarmentAlteration::STATUSES)]]);
        $alteration->update(['status' => $data['status']]);

        return response()->json(['success' => true, 'message' => 'Alteration status updated', 'data' => $alteration->fresh()]);
    }

    // ---- Tailoring payment ledger --------------------------------------------

    public function tailoringPayments(TailoringOrder $order)
    {
        $this->assertInActiveBusiness($order);

        return response()->json([
            'success' => true,
            'message' => 'Tailoring payments retrieved',
            'data' => GarmentOrderPayment::where('order_type', 'tailoring')->where('order_id', $order->id)->latest()->get(),
        ]);
    }

    public function storeTailoringPayment(Request $request, TailoringOrder $order)
    {
        $this->assertInActiveBusiness($order);
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:255',
        ]);

        $order->advance_paid = round((float) $order->advance_paid + (float) $data['amount'], 2);
        $order->recomputeBalance();
        $this->recordPayment('tailoring', $order->id, (float) $data['amount'], $request->user()->id, $data['method'] ?? 'cash', $data['notes'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded',
            'data' => [
                'advance_paid' => $order->advance_paid,
                'balance_due' => $order->balance_due,
            ],
        ]);
    }

    // ---- Helpers -------------------------------------------------------------

    private function validateProfile(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => "{$req}|string|max:150",
            'profile_name' => 'nullable|string|max:120',
            'measurements' => 'required|array',
            'measurements.*' => 'numeric|min:0',
            'is_default' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        return $data;
    }

    private function normaliseDefaultProfile(CustomerMeasurementProfile $profile): void
    {
        if ($profile->is_default && $profile->customer_id) {
            CustomerMeasurementProfile::where('customer_id', $profile->customer_id)
                ->where('id', '!=', $profile->id)
                ->update(['is_default' => false]);
        }
    }

    private function recordPayment(string $type, int $orderId, float $amount, int $userId, string $method = 'cash', ?string $notes = null): void
    {
        GarmentOrderPayment::create([
            'business_type' => Setting::activeBusinessType(),
            'order_type' => $type,
            'order_id' => $orderId,
            'amount' => round($amount, 2),
            'method' => $method,
            'paid_at' => now(),
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    private function nextNumber(string $prefix, string $model, string $column): string
    {
        $base = $prefix.'-'.now()->format('ymd');
        $n = 0;
        while ($model::where($column, $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }
}
