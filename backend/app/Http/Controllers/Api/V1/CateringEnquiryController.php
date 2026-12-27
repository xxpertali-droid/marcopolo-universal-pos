<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEnquiry;
use App\Models\CateringEvent;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CateringEnquiryController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);
        $scope = fn ($q) => $q->where(Setting::activeBusinessScope());

        $query = CateringEnquiry::query()
            ->when(Schema::hasColumn('catering_enquiries', 'business_type'), $scope)
            ->when($request->boolean('trashed'), fn ($q) => $q->onlyTrashed())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.trim($request->input('q')).'%';
                $q->where(function ($w) use ($term) {
                    $w->where('customer_name', 'like', $term)
                        ->orWhere('contact_number', 'like', $term)
                        ->orWhere('whatsapp_number', 'like', $term)
                        ->orWhere('venue', 'like', $term)
                        ->orWhere('event_type', 'like', $term);
                });
            })
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiries retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($e) => $this->present($e)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(CateringEnquiry $cateringEnquiry)
    {
        $this->assertInActiveBusiness($cateringEnquiry);

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiry retrieved successfully',
            'data' => $this->present($cateringEnquiry),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateEnquiry($request);
        if (Schema::hasColumn('catering_enquiries', 'business_type')) {
            $data['business_type'] = Setting::activeBusinessType();
        }
        if (! empty($data['assigned_user_id'])) {
            $userType = \App\Models\User::whereKey($data['assigned_user_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($userType)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The assigned staff member belongs to another business type.',
                ], 422);
            }
        }

        $enquiry = CateringEnquiry::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiry created successfully',
            'data' => $this->present($enquiry),
        ], 201);
    }

    public function update(Request $request, CateringEnquiry $cateringEnquiry)
    {
        $this->assertInActiveBusiness($cateringEnquiry);

        $data = $this->validateEnquiry($request);
        if (! empty($data['assigned_user_id'])) {
            $userType = \App\Models\User::whereKey($data['assigned_user_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($userType)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The assigned staff member belongs to another business type.',
                ], 422);
            }
        }
        $cateringEnquiry->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiry updated successfully',
            'data' => $this->present($cateringEnquiry->fresh()),
        ]);
    }

    /**
     * Archive (soft delete) an enquiry.
     */
    public function destroy(CateringEnquiry $cateringEnquiry)
    {
        $this->assertInActiveBusiness($cateringEnquiry);

        $cateringEnquiry->delete();

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiry archived.',
        ]);
    }

    /**
     * Restore an archived enquiry.
     */
    public function restore(Request $request, int $id)
    {
        $enquiry = CateringEnquiry::withTrashed()->findOrFail($id);
        $this->assertInActiveBusiness($enquiry);

        $enquiry->restore();

        return response()->json([
            'success' => true,
            'message' => 'Catering enquiry restored.',
            'data' => $this->present($enquiry->fresh()),
        ]);
    }

    /**
     * Convert an enquiry into a catering booking. Idempotent: if the enquiry was
     * already converted, the existing booking is returned so a duplicate is
     * never created.
     */
    public function convert(Request $request, CateringEnquiry $cateringEnquiry)
    {
        $this->assertInActiveBusiness($cateringEnquiry);

        if ($cateringEnquiry->isConverted() && $cateringEnquiry->convertedEvent()->exists()) {
            return response()->json([
                'success' => true,
                'message' => 'This enquiry is already converted.',
                'data' => $this->present($cateringEnquiry->fresh()),
                'event' => app(CateringEventController::class)->present($cateringEnquiry->convertedEvent),
            ]);
        }

        $eventType = in_array($cateringEnquiry->event_type, ['wedding', 'walima', 'party', 'other'], true)
            ? $cateringEnquiry->event_type
            : 'other';

        $event = CateringEvent::create([
            'title' => $cateringEnquiry->event_type ?: $cateringEnquiry->customer_name,
            'event_type' => $eventType,
            'client_name' => $cateringEnquiry->customer_name,
            'client_phone' => $cateringEnquiry->contact_number ?: $cateringEnquiry->whatsapp_number,
            'event_date' => $cateringEnquiry->event_date ?: now()->addDays(7)->toDateString(),
            'venue' => $cateringEnquiry->venue,
            'guests' => $cateringEnquiry->expected_guests,
            'total' => $cateringEnquiry->estimated_budget,
            'advance_paid' => 0,
            'status' => 'booked',
            ...(Schema::hasColumn('catering_events', 'business_type')
                ? ['business_type' => Setting::activeBusinessType()]
                : []),
        ]);

        $cateringEnquiry->update([
            'converted_event_id' => $event->id,
            'status' => 'confirmed',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Enquiry converted to booking.',
            'data' => $this->present($cateringEnquiry->fresh()),
            'event' => app(CateringEventController::class)->present($event),
        ], 201);
    }

    private function validateEnquiry(Request $request): array
    {
        return $request->validate([
            'customer_name' => 'required|string|max:150',
            'contact_number' => 'nullable|string|max:40',
            'whatsapp_number' => 'nullable|string|max:40',
            'event_type' => 'nullable|string|max:100',
            'event_date' => 'nullable|date',
            'expected_guests' => 'nullable|integer|min:0',
            'venue' => 'nullable|string|max:200',
            'location' => 'nullable|string|max:200',
            'required_menu' => 'nullable|string|max:500',
            'estimated_budget' => 'nullable|numeric|min:0',
            'special_requirements' => 'nullable|string|max:2000',
            'follow_up_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'status' => ['nullable', Rule::in(CateringEnquiry::STATUSES)],
            'assigned_user_id' => 'nullable|integer|exists:users,id',
        ]);
    }

    private function present(CateringEnquiry $e): array
    {
        return [
            'id' => $e->id,
            'customer_name' => $e->customer_name,
            'contact_number' => $e->contact_number,
            'whatsapp_number' => $e->whatsapp_number,
            'event_type' => $e->event_type,
            'event_date' => $e->event_date?->toDateString(),
            'expected_guests' => $e->expected_guests,
            'venue' => $e->venue,
            'location' => $e->location,
            'required_menu' => $e->required_menu,
            'estimated_budget' => $e->estimated_budget,
            'special_requirements' => $e->special_requirements,
            'follow_up_date' => $e->follow_up_date?->toDateString(),
            'notes' => $e->notes,
            'status' => $e->status,
            'assigned_user_id' => $e->assigned_user_id,
            'assigned_user_name' => $e->assignedUser?->name,
            'converted_event_id' => $e->converted_event_id,
            'converted' => $e->isConverted(),
            'created_at' => $e->created_at,
            'updated_at' => $e->updated_at,
        ];
    }
}
