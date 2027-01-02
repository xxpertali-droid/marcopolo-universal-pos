<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\DeliveryZone;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryZoneController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = DeliveryZone::query()
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->has('city')) {
            $query->where('city', $request->input('city'));
        }
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $zones = $query->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Delivery zones retrieved',
            'data' => $zones->map(fn ($z) => $this->present($z))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('delivery_zones', 'name')
                ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType()))],
            'city' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive',
            'delivery_fee' => 'required|numeric|min:0',
            'minimum_order_amount' => 'nullable|numeric|min:0',
        ]);

        $zone = DeliveryZone::create([
            'name' => $data['name'],
            'business_type' => Setting::activeBusinessType(),
            'city' => $data['city'] ?? 'Karachi',
            'status' => $data['status'] ?? 'active',
            'delivery_fee' => $data['delivery_fee'],
            'minimum_order_amount' => $data['minimum_order_amount'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Delivery zone created',
            'data' => $this->present($zone),
        ], 201);
    }

    public function update(Request $request, DeliveryZone $deliveryZone)
    {
        $this->assertInActiveBusiness($deliveryZone);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('delivery_zones', 'name')
                ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType()))
                ->ignore($deliveryZone->id)],
            'city' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive',
            'delivery_fee' => 'required|numeric|min:0',
            'minimum_order_amount' => 'nullable|numeric|min:0',
        ]);

        $deliveryZone->update([
            'name' => $data['name'],
            'city' => $data['city'] ?? $deliveryZone->city,
            'status' => $data['status'] ?? $deliveryZone->status,
            'delivery_fee' => $data['delivery_fee'],
            'minimum_order_amount' => $data['minimum_order_amount'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Delivery zone updated',
            'data' => $this->present($deliveryZone->fresh()),
        ]);
    }

    public function destroy(DeliveryZone $deliveryZone)
    {
        $this->assertInActiveBusiness($deliveryZone);
        $deliveryZone->delete();

        return response()->json(['success' => true, 'message' => 'Delivery zone deleted']);
    }

    /**
     * Resolve the delivery charge for an order amount + (optional) zone.
     * Used at checkout to auto-apply the zone fee / free-delivery threshold.
     */
    public function quote(Request $request)
    {
        $data = $request->validate([
            'zone_id' => 'nullable|integer|exists:delivery_zones,id',
            'subtotal' => 'nullable|numeric|min:0',
        ]);

        $subtotal = (float) ($data['subtotal'] ?? 0);
        $freeAbove = (float) Setting::value('delivery_free_above', 0);

        if ($freeAbove > 0 && $subtotal >= $freeAbove) {
            return response()->json([
                'success' => true,
                'message' => 'Free delivery',
                'data' => ['delivery_charge' => 0, 'zone' => null, 'free_delivery' => true],
            ]);
        }

        $zone = ! empty($data['zone_id'])
            ? DeliveryZone::whereKey($data['zone_id'])->where('status', 'active')->first()
            : null;

        if ($zone && $zone->minimum_order_amount !== null && $subtotal < (float) $zone->minimum_order_amount) {
            return response()->json([
                'success' => false,
                'message' => 'Minimum order amount for zone "'.$zone->name.'" is '.$zone->minimum_order_amount.'.',
                'data' => ['delivery_charge' => null, 'minimum_order_amount' => $zone->minimum_order_amount],
            ], 422);
        }

        $fallback = (float) Setting::value('delivery_charge', 0);
        $charge = $zone ? (float) $zone->delivery_fee : $fallback;

        return response()->json([
            'success' => true,
            'message' => 'Delivery quote',
            'data' => [
                'delivery_charge' => round($charge, 2),
                'zone' => $zone ? $this->present($zone) : null,
                'free_delivery' => false,
            ],
        ]);
    }

    private function present(DeliveryZone $z): array
    {
        return [
            'id' => $z->id,
            'name' => $z->name,
            'city' => $z->city,
            'status' => $z->status,
            'delivery_fee' => $z->delivery_fee,
            'minimum_order_amount' => $z->minimum_order_amount,
        ];
    }
}
