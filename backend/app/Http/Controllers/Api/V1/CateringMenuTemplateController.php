<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringMenuTemplate;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Catering menu templates (module: bulk_menus).
 *
 * A template is a named, reusable set of menu lines (product + quantity +
 * optional unit price) that can be dropped into any catering event's menu in
 * one click. Scoped to the active business type so one vertical's templates
 * never leak into another.
 */
class CateringMenuTemplateController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $scope = fn ($q) => $q->where(Setting::activeBusinessScope());

        $query = CateringMenuTemplate::query()
            ->when(Schema::hasColumn('catering_menu_templates', 'business_type'), $scope)
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name');

        return response()->json([
            'success' => true,
            'message' => 'Catering menu templates retrieved',
            'data' => $query->get()->map(fn (CateringMenuTemplate $t) => $this->present($t))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateTemplate($request);
        if (Schema::hasColumn('catering_menu_templates', 'business_type')) {
            $data['business_type'] = Setting::activeBusinessType();
        }

        $template = CateringMenuTemplate::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Menu template created',
            'data' => $this->present($template),
        ], 201);
    }

    public function update(Request $request, CateringMenuTemplate $menuTemplate)
    {
        $this->assertInActiveBusiness($menuTemplate);

        $data = $this->validateTemplate($request);
        $menuTemplate->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Menu template updated',
            'data' => $this->present($menuTemplate->fresh()),
        ]);
    }

    public function destroy(CateringMenuTemplate $menuTemplate)
    {
        $this->assertInActiveBusiness($menuTemplate);

        $menuTemplate->delete();

        return response()->json([
            'success' => true,
            'message' => 'Menu template deleted',
        ]);
    }

    private function validateTemplate(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        return $data;
    }

    private function present(CateringMenuTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'items' => $t->items ?? [],
            'is_active' => (bool) $t->is_active,
            'created_at' => $t->created_at,
        ];
    }
}
