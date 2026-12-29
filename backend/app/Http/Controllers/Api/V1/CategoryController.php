<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;
    public function index(Request $request)
    {
        $categories = Category::withCount('products')
            // Strict, server-side enforcement: only the active business's categories.
            // Untagged (legacy) categories are treated as belonging (safe migration).
            ->where(Setting::activeBusinessScope())
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Categories retrieved successfully',
            'data' => $categories,
        ]);
    }

    public function store(Request $request)
    {
        $activeType = Setting::activeBusinessType();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('categories', 'name')->where(fn ($q) => $q->where('business_type', $activeType))],
            'description' => 'nullable|string|max:255',
            'business_type' => 'nullable|string|in:retail,grocery,restaurant,bakery,medical,hotel,catering,wholesale,general',
        ]);

        // Ownership: categories can only be created for the ACTIVE business type.
        if (isset($data['business_type']) && $data['business_type'] !== $activeType) {
            return response()->json([
                'success' => false,
                'message' => 'Categories can only be created for the active business type.',
            ], 403);
        }

        $category = Category::create([
            'name' => $data['name'],
            'slug' => Str::slug($data['name']).'-'.Str::random(4),
            'description' => $data['description'] ?? null,
            'business_type' => $activeType,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Category created successfully',
            'data' => $category,
        ], 201);
    }

    public function update(Request $request, Category $category)
    {
        $this->assertCategoryInActiveBusiness($category);
        $activeType = Setting::activeBusinessType();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('categories', 'name')->where(fn ($q) => $q->where('business_type', $activeType))->ignore($category->id)],
            'description' => 'nullable|string|max:255',
            'business_type' => 'nullable|string|in:retail,grocery,restaurant,bakery,medical,hotel,catering,wholesale,general',
        ]);

        // Never let a client re-tag a category to another business type.
        if (isset($data['business_type']) && $data['business_type'] !== $activeType) {
            return response()->json([
                'success' => false,
                'message' => 'A category cannot be moved to another business type.',
            ], 403);
        }

        $category->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Category updated successfully',
            'data' => $category->fresh(),
        ]);
    }

    public function destroy(Category $category)
    {
        $this->assertCategoryInActiveBusiness($category);

        if ($category->products()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a category that still has products',
            ], 409);
        }

        $category->delete();

        return response()->json([
            'success' => true,
            'message' => 'Category deleted successfully',
        ]);
    }

    /**
     * Bulk category actions (admin only). Scoped to the active business type.
     * Supported actions: delete (only categories with no products).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Category::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->products()->exists()) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'parent_id' => ['type' => 'fk', 'model' => Category::class, 'scope' => 'business_type', 'self_ref' => true],
                'description' => ['type' => 'string'],
            ]),
        ], 'categories');
    }

    /**
     * Guard: reject access to a category that does not belong to the active
     * business type. Prevents cross-business access by manipulating a category ID.
     * A NULL business_type (legacy) is treated as belonging (safe migration).
     */
    private function assertCategoryInActiveBusiness(Category $category): void
    {
        if (! $this->belongsToActiveBusiness($category->business_type)) {
            abort(403, 'This category belongs to another business type.');
        }
    }

    /**
     * A record belongs to the active business when it is untagged (legacy) or
     * explicitly tagged with the active type. Mirrors GuardsBusinessType.
     */
    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }
}
