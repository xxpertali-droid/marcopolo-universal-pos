<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentCollection;
use App\Models\GarmentColor;
use App\Models\GarmentFabric;
use App\Models\GarmentSize;
use App\Models\GarmentSizeChart;
use App\Models\GarmentStyle;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Garments master data: sizes, colours, fabrics, styles, collections and size
 * charts. Every record is business-type scoped so only the active garments
 * vertical sees its own masters.
 */
class GarmentsCatalogController extends Controller
{
    use GuardsBusinessType;

    // ---- Sizes ---------------------------------------------------------------

    public function sizes()
    {
        return $this->listResponse(GarmentSize::query()->orderBy('sort_order')->orderBy('name')->get());
    }

    public function storeSize(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:40',
            'code' => 'nullable|string|max:40',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $size = GarmentSize::create($data);

        return response()->json(['success' => true, 'message' => 'Size created', 'data' => $size], 201);
    }

    public function updateSize(Request $request, GarmentSize $garmentSize)
    {
        $this->assertInActiveBusiness($garmentSize);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:40',
            'code' => 'nullable|string|max:40',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);
        $garmentSize->update($data);

        return response()->json(['success' => true, 'message' => 'Size updated', 'data' => $garmentSize->fresh()]);
    }

    public function destroySize(GarmentSize $garmentSize)
    {
        $this->assertInActiveBusiness($garmentSize);
        $garmentSize->delete();

        return response()->json(['success' => true, 'message' => 'Size removed']);
    }

    // ---- Colours -------------------------------------------------------------

    public function colors()
    {
        return $this->listResponse(GarmentColor::query()->orderBy('name')->get());
    }

    public function storeColor(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:60',
            'code' => 'nullable|string|max:40',
            'hex' => 'nullable|string|max:12',
            'family' => 'nullable|string|max:40',
            'is_active' => 'nullable|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $color = GarmentColor::create($data);

        return response()->json(['success' => true, 'message' => 'Colour created', 'data' => $color], 201);
    }

    public function updateColor(Request $request, GarmentColor $garmentColor)
    {
        $this->assertInActiveBusiness($garmentColor);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:60',
            'code' => 'nullable|string|max:40',
            'hex' => 'nullable|string|max:12',
            'family' => 'nullable|string|max:40',
            'is_active' => 'nullable|boolean',
        ]);
        $garmentColor->update($data);

        return response()->json(['success' => true, 'message' => 'Colour updated', 'data' => $garmentColor->fresh()]);
    }

    public function destroyColor(GarmentColor $garmentColor)
    {
        $this->assertInActiveBusiness($garmentColor);
        $garmentColor->delete();

        return response()->json(['success' => true, 'message' => 'Colour removed']);
    }

    // ---- Fabrics -------------------------------------------------------------

    public function fabrics()
    {
        return $this->listResponse(GarmentFabric::with('supplier:id,name')->orderBy('name')->get());
    }

    public function storeFabric(Request $request)
    {
        $data = $this->validateFabric($request);
        $data['business_type'] = Setting::activeBusinessType();
        $fabric = GarmentFabric::create($data);

        return response()->json(['success' => true, 'message' => 'Fabric created', 'data' => $fabric], 201);
    }

    public function updateFabric(Request $request, GarmentFabric $garmentFabric)
    {
        $this->assertInActiveBusiness($garmentFabric);
        $garmentFabric->update($this->validateFabric($request, true));

        return response()->json(['success' => true, 'message' => 'Fabric updated', 'data' => $garmentFabric->fresh()]);
    }

    public function destroyFabric(GarmentFabric $garmentFabric)
    {
        $this->assertInActiveBusiness($garmentFabric);
        $garmentFabric->delete();

        return response()->json(['success' => true, 'message' => 'Fabric removed']);
    }

    // ---- Styles --------------------------------------------------------------

    public function styles()
    {
        return $this->listResponse(GarmentStyle::query()->orderBy('name')->get());
    }

    public function storeStyle(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:40',
            'description' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $style = GarmentStyle::create($data);

        return response()->json(['success' => true, 'message' => 'Style created', 'data' => $style], 201);
    }

    public function updateStyle(Request $request, GarmentStyle $garmentStyle)
    {
        $this->assertInActiveBusiness($garmentStyle);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'code' => 'nullable|string|max:40',
            'description' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean',
        ]);
        $garmentStyle->update($data);

        return response()->json(['success' => true, 'message' => 'Style updated', 'data' => $garmentStyle->fresh()]);
    }

    public function destroyStyle(GarmentStyle $garmentStyle)
    {
        $this->assertInActiveBusiness($garmentStyle);
        $garmentStyle->delete();

        return response()->json(['success' => true, 'message' => 'Style removed']);
    }

    // ---- Collections ---------------------------------------------------------

    public function collections(Request $request)
    {
        $query = GarmentCollection::query()->orderByDesc('year')->orderBy('name');
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return $this->listResponse($query->get());
    }

    public function storeCollection(Request $request)
    {
        $data = $this->validateCollection($request);
        $data['business_type'] = Setting::activeBusinessType();
        $collection = GarmentCollection::create($data);

        return response()->json(['success' => true, 'message' => 'Collection created', 'data' => $collection], 201);
    }

    public function updateCollection(Request $request, GarmentCollection $garmentCollection)
    {
        $this->assertInActiveBusiness($garmentCollection);
        $garmentCollection->update($this->validateCollection($request, true));

        return response()->json(['success' => true, 'message' => 'Collection updated', 'data' => $garmentCollection->fresh()]);
    }

    public function destroyCollection(GarmentCollection $garmentCollection)
    {
        $this->assertInActiveBusiness($garmentCollection);
        $garmentCollection->delete();

        return response()->json(['success' => true, 'message' => 'Collection removed']);
    }

    // ---- Size charts ---------------------------------------------------------

    public function sizeCharts()
    {
        return $this->listResponse(
            GarmentSizeChart::with('category:id,name', 'collection:id,name')->latest()->get()
        );
    }

    public function storeSizeChart(Request $request)
    {
        $data = $this->validateSizeChart($request);
        $data['business_type'] = Setting::activeBusinessType();
        $chart = GarmentSizeChart::create($data);

        return response()->json(['success' => true, 'message' => 'Size chart created', 'data' => $chart], 201);
    }

    public function updateSizeChart(Request $request, GarmentSizeChart $garmentSizeChart)
    {
        $this->assertInActiveBusiness($garmentSizeChart);
        $garmentSizeChart->update($this->validateSizeChart($request, true));

        return response()->json(['success' => true, 'message' => 'Size chart updated', 'data' => $garmentSizeChart->fresh()]);
    }

    public function destroySizeChart(GarmentSizeChart $garmentSizeChart)
    {
        $this->assertInActiveBusiness($garmentSizeChart);
        $garmentSizeChart->delete();

        return response()->json(['success' => true, 'message' => 'Size chart removed']);
    }

    // ---- Helpers -------------------------------------------------------------

    private function listResponse($rows)
    {
        return response()->json(['success' => true, 'message' => 'Retrieved', 'data' => $rows]);
    }

    private function validateFabric(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:120",
            'code' => 'nullable|string|max:40',
            'composition' => 'nullable|string|max:120',
            'unit' => 'nullable|string|max:20',
            'cost_per_unit' => 'nullable|numeric|min:0',
            'color' => 'nullable|string|max:60',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'is_active' => 'nullable|boolean',
        ]);
    }

    private function validateCollection(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:120",
            'season' => 'nullable|string|max:40',
            'year' => 'nullable|integer|min:1900|max:2100',
            'launch_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:launch_date',
            'status' => ['nullable', Rule::in(['planned', 'active', 'archived'])],
            'description' => 'nullable|string|max:500',
        ]);
    }

    private function validateSizeChart(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:120",
            'category_id' => 'nullable|integer|exists:categories,id',
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'unit' => 'nullable|string|max:10',
            'rows' => 'nullable|array',
            'rows.*' => 'array',
            'notes' => 'nullable|string|max:500',
        ]);
    }
}
