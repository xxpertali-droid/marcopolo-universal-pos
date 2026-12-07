<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ModifierController extends Controller
{
    use GuardsBusinessType;

    /**
     * All modifier groups (with options), optionally filtered by product.
     */
    public function index(Request $request)
    {
        $query = ModifierGroup::with('options');

        if ($request->has('product_id')) {
            $query->whereHas('products', fn ($q) => $q->whereKey($request->input('product_id')));
        }

        $groups = $query->orderBy('sort_order')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Modifier groups retrieved',
            'data' => $groups->map(fn ($g) => $this->presentGroup($g))->values(),
        ]);
    }

    /**
     * The modifier groups attached to a product (with their options).
     */
    public function forProduct(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $groups = $product->modifierGroups()->with('options')->orderBy('sort_order')->get();

        return response()->json([
            'success' => true,
            'message' => 'Product modifiers retrieved',
            'data' => $groups->map(fn ($g) => $this->presentGroup($g))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateGroup($request);
        $group = ModifierGroup::create([
            'name' => $data['name'],
            'business_type' => Setting::activeBusinessType(),
            'is_required' => $data['is_required'] ?? false,
            'is_multiple' => $data['is_multiple'] ?? false,
            'min_selections' => $data['min_selections'] ?? 0,
            'max_selections' => $data['max_selections'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        $this->syncOptions($group, $data['options'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Modifier group created',
            'data' => $this->presentGroup($group->load('options')),
        ], 201);
    }

    public function update(Request $request, ModifierGroup $group)
    {
        $data = $this->validateGroup($request);
        $group->update([
            'name' => $data['name'],
            'is_required' => $data['is_required'] ?? false,
            'is_multiple' => $data['is_multiple'] ?? false,
            'min_selections' => $data['min_selections'] ?? 0,
            'max_selections' => $data['max_selections'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        if (array_key_exists('options', $data)) {
            $this->syncOptions($group, $data['options']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Modifier group updated',
            'data' => $this->presentGroup($group->fresh()->load('options')),
        ]);
    }

    public function destroy(ModifierGroup $group)
    {
        $group->delete();

        return response()->json([
            'success' => true,
            'message' => 'Modifier group deleted',
        ]);
    }

    /**
     * Attach (sync) modifier groups to a product.
     */
    public function attachToProduct(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $data = $request->validate([
            'group_ids' => 'required|array',
            'group_ids.*' => 'integer|exists:modifier_groups,id',
        ]);

        // A group must belong to the active business before it can be attached.
        foreach ($data['group_ids'] as $groupId) {
            $type = ModifierGroup::whereKey($groupId)->value('business_type');
            if (! $this->belongsToActiveBusiness($type)) {
                throw ValidationException::withMessages([
                    'group_ids' => 'A selected modifier group belongs to another business type.',
                ]);
            }
        }

        $product->modifierGroups()->sync($data['group_ids']);

        return response()->json([
            'success' => true,
            'message' => 'Modifier groups attached to product',
            'data' => $product->modifierGroups()->with('options')->get()->map(fn ($g) => $this->presentGroup($g))->values(),
        ]);
    }

    private function syncOptions(ModifierGroup $group, array $options): void
    {
        $keep = [];
        foreach ($options as $opt) {
            if (! empty($opt['id'])) {
                $option = ModifierOption::where('modifier_group_id', $group->id)->find($opt['id']);
                if ($option) {
                    $option->update([
                        'name' => $opt['name'],
                        'extra_price' => $opt['extra_price'] ?? 0,
                        'is_default' => $opt['is_default'] ?? false,
                        'is_active' => $opt['is_active'] ?? true,
                        'sort_order' => $opt['sort_order'] ?? 0,
                    ]);
                    $keep[] = $option->id;
                    continue;
                }
            }
            $created = ModifierOption::create([
                'modifier_group_id' => $group->id,
                'name' => $opt['name'],
                'extra_price' => $opt['extra_price'] ?? 0,
                'is_default' => $opt['is_default'] ?? false,
                'is_active' => $opt['is_active'] ?? true,
                'sort_order' => $opt['sort_order'] ?? 0,
            ]);
            $keep[] = $created->id;
        }

        // Drop options not sent (soft: actually delete so a removed add-on
        // disappears from the menu; past orders keep their snapshot).
        $group->options()->whereNotIn('id', $keep)->delete();
    }

    private function validateGroup(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:150',
            'is_required' => 'nullable|boolean',
            'is_multiple' => 'nullable|boolean',
            'min_selections' => 'nullable|integer|min:0',
            'max_selections' => 'nullable|integer|min:1',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
            'options' => 'nullable|array',
            'options.*.id' => 'nullable|integer',
            'options.*.name' => 'required|string|max:150',
            'options.*.extra_price' => 'nullable|numeric|min:0',
            'options.*.is_default' => 'nullable|boolean',
            'options.*.is_active' => 'nullable|boolean',
            'options.*.sort_order' => 'nullable|integer|min:0',
        ]);
    }

    private function presentGroup(ModifierGroup $g): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'is_required' => (bool) $g->is_required,
            'is_multiple' => (bool) $g->is_multiple,
            'min_selections' => $g->min_selections,
            'max_selections' => $g->max_selections,
            'is_active' => (bool) $g->is_active,
            'sort_order' => $g->sort_order,
            'options' => $g->options->map(fn ($o) => [
                'id' => $o->id,
                'name' => $o->name,
                'extra_price' => $o->extra_price,
                'is_default' => (bool) $o->is_default,
                'is_active' => (bool) $o->is_active,
                'sort_order' => $o->sort_order,
            ])->values(),
            'products_count' => $g->products()->count(),
        ];
    }
}
