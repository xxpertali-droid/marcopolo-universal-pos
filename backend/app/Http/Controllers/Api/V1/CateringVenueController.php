<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringVenue;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Catering venue master — named venues with capacity and rental cost, scoped to
 * the active business type.
 */
class CateringVenueController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringVenue::query()
            ->when(Schema::hasColumn('catering_venues', 'business_type'), fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name');

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function show(CateringVenue $cateringVenue)
    {
        $this->assertInActiveBusiness($cateringVenue);

        return response()->json(['success' => true, 'data' => $cateringVenue]);
    }

    public function store(Request $request)
    {
        $data = $this->validateVenue($request);
        $data['business_type'] = Setting::activeBusinessType();

        $venue = CateringVenue::create($data);

        return response()->json(['success' => true, 'message' => 'Venue created', 'data' => $venue], 201);
    }

    public function update(Request $request, CateringVenue $cateringVenue)
    {
        $this->assertInActiveBusiness($cateringVenue);

        $cateringVenue->update($this->validateVenue($request, true));

        return response()->json(['success' => true, 'message' => 'Venue updated', 'data' => $cateringVenue->fresh()]);
    }

    public function destroy(CateringVenue $cateringVenue)
    {
        $this->assertInActiveBusiness($cateringVenue);

        $cateringVenue->delete();

        return response()->json(['success' => true, 'message' => 'Venue removed']);
    }

    private function validateVenue(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:150",
            'address' => 'nullable|string|max:255',
            'capacity' => 'nullable|integer|min:0',
            'rental_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);
    }
}
