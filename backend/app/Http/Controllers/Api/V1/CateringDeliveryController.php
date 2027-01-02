<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringDelivery;
use App\Models\CateringEvent;
use Illuminate\Http\Request;

/**
 * Delivery & logistics for a catering event — vehicle, driver, setup time.
 * One delivery record per event (upsert); scoped via the event's business_type.
 */
class CateringDeliveryController extends Controller
{
    use GuardsBusinessType;

    public function show(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $delivery = CateringDelivery::where('catering_event_id', $cateringEvent->id)->first();

        return response()->json(['success' => true, 'data' => $delivery ? $this->present($delivery) : null]);
    }

    public function upsert(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $request->validate([
            'vehicle' => 'nullable|string|max:80',
            'driver_name' => 'nullable|string|max:120',
            'driver_phone' => 'nullable|string|max:40',
            'setup_time' => 'nullable|date',
            'scheduled_at' => 'nullable|date',
            'delivered_at' => 'nullable|date',
            'cost' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:255',
        ]);

        $delivery = CateringDelivery::updateOrCreate(
            ['catering_event_id' => $cateringEvent->id],
            $data
        );

        return response()->json(['success' => true, 'message' => 'Delivery details saved', 'data' => $this->present($delivery)]);
    }

    private function present(CateringDelivery $d): array
    {
        return [
            'id' => $d->id,
            'catering_event_id' => $d->catering_event_id,
            'vehicle' => $d->vehicle,
            'driver_name' => $d->driver_name,
            'driver_phone' => $d->driver_phone,
            'setup_time' => $d->setup_time?->toISOString(),
            'scheduled_at' => $d->scheduled_at?->toISOString(),
            'delivered_at' => $d->delivered_at?->toISOString(),
            'cost' => (float) $d->cost,
            'status' => $d->status,
            'notes' => $d->notes,
        ];
    }
}
