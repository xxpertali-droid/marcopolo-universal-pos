<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\HotelRateRule;
use App\Models\HotelRoom;
use App\Models\Setting;
use App\Services\HotelRateService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hotel seasonal / dynamic pricing rules (admin).
 *
 * Rules override a room's base rate for a date window, optionally scoped to one
 * room or one room type. The service resolves the effective rate at booking
 * time (see HotelRateService); this controller manages the rule catalog.
 */
class HotelRateRuleController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private HotelRateService $rates)
    {
    }

    /**
     * List rules (optionally active-only or covering a date), newest first.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = HotelRateRule::with('room:id,number,type')
            ->where('business_type', Setting::activeBusinessType())
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->when($request->filled('date'), function ($q) use ($request) {
                $date = $request->input('date');
                $q->where('start_date', '<=', $date)->where('end_date', '>=', $date);
            })
            ->latest();

        if ($request->boolean('all')) {
            $rows = $query->limit(200)->get();

            return response()->json([
                'success' => true,
                'message' => 'Rate rules retrieved',
                'data' => ['items' => $rows->map(fn ($r) => $this->present($r)), 'meta' => ['total' => $rows->count()]],
            ]);
        }

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Rate rules retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($r) => $this->present($r)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * The effective rate for a room on a date, resolved by the rule engine.
     * Also returns the base rate so the UI can show the override delta.
     */
    public function resolve(Request $request)
    {
        $data = $request->validate([
            'room_id' => 'required|exists:hotel_rooms,id',
            'date' => 'required|date',
        ]);

        $room = HotelRoom::findOrFail($data['room_id']);
        $date = \Carbon\Carbon::parse($data['date'])->toDateString();

        return response()->json([
            'success' => true,
            'message' => 'Effective rate resolved',
            'data' => [
                'room_id' => $room->id,
                'date' => $date,
                'base_rate' => (float) $room->rate_per_night,
                'effective_rate' => $this->rates->rateFor($room, $date),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateRule($request);

        $rule = HotelRateRule::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()->id,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Rate rule created',
            'data' => $this->present($rule->load('room:id,number,type')),
        ], 201);
    }

    public function update(Request $request, HotelRateRule $hotelRateRule)
    {
        $this->assertInActiveBusiness($hotelRateRule);

        $data = $this->validateRule($request);

        $hotelRateRule->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Rate rule updated',
            'data' => $this->present($hotelRateRule->fresh()->load('room:id,number,type')),
        ]);
    }

    public function destroy(HotelRateRule $hotelRateRule)
    {
        $this->assertInActiveBusiness($hotelRateRule);

        $hotelRateRule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Rate rule deleted',
        ]);
    }

    /**
     * Bulk actions: activate, deactivate, delete.
     */
    public function bulk(Request $request)
    {
        $action = $request->input('action');
        $ids = $request->input('ids', []);

        if (! is_array($ids) || count($ids) === 0) {
            return response()->json(['success' => false, 'message' => 'No rule ids given.'], 422);
        }
        if (! in_array($action, ['activate', 'deactivate', 'delete'], true)) {
            return response()->json(['success' => false, 'message' => 'Unsupported bulk action.'], 422);
        }

        $rules = HotelRateRule::whereIn('id', $ids)->where('business_type', Setting::activeBusinessType())->get();
        $processed = 0;

        foreach ($rules as $rule) {
            if ($action === 'delete') {
                $rule->delete();
            } else {
                $rule->update(['is_active' => $action === 'activate']);
            }
            $processed++;
        }

        return response()->json([
            'success' => true,
            'message' => "{$processed} rule(s) processed",
            'data' => ['processed' => $processed],
        ]);
    }

    private function validateRule(Request $request): array
    {
        return $request->validate([
            'room_id' => 'nullable|exists:hotel_rooms,id',
            'room_type' => 'nullable|string|max:100',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'rate' => 'required|numeric|min:0',
            'priority' => 'nullable|integer|min:0|max:99',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);
    }

    private function present(HotelRateRule $r): array
    {
        return [
            'id' => $r->id,
            'business_type' => $r->business_type,
            'room_id' => $r->room_id,
            'room' => $r->relationLoaded('room') && $r->room ? ['id' => $r->room->id, 'number' => $r->room->number, 'type' => $r->room->type] : null,
            'room_type' => $r->room_type,
            'start_date' => $r->start_date?->toDateString(),
            'end_date' => $r->end_date?->toDateString(),
            'rate' => $r->rate,
            'priority' => $r->priority,
            'is_active' => (bool) $r->is_active,
            'notes' => $r->notes,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
