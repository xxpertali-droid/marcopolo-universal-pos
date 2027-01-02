<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventQuote;
use App\Models\Setting;
use App\Services\CateringCostingService;
use Illuminate\Http\Request;

/**
 * Versioned event quotations. Every guest-count / menu / pricing change creates
 * a new immutable snapshot; earlier versions stay readable for history.
 */
class CateringQuoteController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEventQuote::with('event:id,title,client_name,event_date,business_type')
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when(! $request->filled('catering_event_id'), function ($q) {
                $q->whereHas('event', fn ($e) => $e->where(Setting::activeBusinessScope()));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('version');

        return response()->json([
            'success' => true,
            'data' => $query->limit(200)->get()->map(fn ($q) => $this->present($q))->values(),
        ]);
    }

    public function show(CateringEventQuote $cateringQuote)
    {
        $this->assertInActiveBusiness($cateringQuote->event);

        return response()->json(['success' => true, 'data' => $this->present($cateringQuote)]);
    }

    /**
     * Create a new quotation snapshot from the event's current terms.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $quote = app(CateringCostingService::class)->snapshot($event, $request->user()?->id, $data['notes'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Quotation snapshot created',
            'data' => $this->present($quote),
        ], 201);
    }

    private function present(CateringEventQuote $q): array
    {
        return [
            'id' => $q->id,
            'catering_event_id' => $q->catering_event_id,
            'event_title' => $q->event?->title,
            'event_date' => $q->event?->event_date?->toDateString(),
            'version' => $q->version,
            'guest_count' => $q->guest_count,
            'pricing_mode' => $q->pricing_mode,
            'per_head_rate' => (float) $q->per_head_rate,
            'package_price' => (float) $q->package_price,
            'discount' => (float) $q->discount,
            'extra_items' => $q->extra_items ?? [],
            'menu' => $q->menu ?? [],
            'recipe_items' => $q->recipe_items ?? [],
            'total' => (float) $q->total,
            'cost' => (float) $q->cost,
            'notes' => $q->notes,
            'created_at' => $q->created_at?->toISOString(),
        ];
    }
}
