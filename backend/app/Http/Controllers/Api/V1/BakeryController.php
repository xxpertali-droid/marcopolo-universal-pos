<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\BakeryDiscountRule;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionPlan;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Setting;
use App\Services\BakeryService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BakeryController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function __construct(private BakeryService $bakery) {}

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        // Recipes have no business_type column — scope through the linked
        // product (the same rule the bulk recipe action uses) so one vertical
        // never lists another vertical's recipes.
        $paginator = Recipe::with('product:id,name,sku')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->withCount('ingredients')
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Recipes retrieved successfully',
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

    public function show(Recipe $recipe)
    {
        $this->assertRecipeInActiveBusiness($recipe);
        $recipe->load('product:id,name,sku', 'ingredients.ingredient:id,name,sku');

        return response()->json([
            'success' => true,
            'message' => 'Recipe retrieved successfully',
            'data' => $this->present($recipe),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateRecipe($request);

        // Ownership: a recipe and its ingredients can only reference the active
        // business's products.
        $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        foreach ($data['ingredients'] ?? [] as $ing) {
            $this->assertProductIdInActiveBusiness((int) $ing['product_id']);
        }

        $recipe = DB::transaction(function () use ($data) {
            $recipe = Recipe::create([
                'product_id' => $data['product_id'],
                'name' => $data['name'],
                'yield_qty' => $data['yield_qty'] ?? 1,
                'cost' => $data['cost'] ?? 0,
            ]);

            foreach ($data['ingredients'] ?? [] as $ing) {
                RecipeIngredient::create([
                    'recipe_id' => $recipe->id,
                    'ingredient_product_id' => $ing['product_id'],
                    'qty' => $ing['qty'],
                    'unit' => $ing['unit'] ?? 'unit',
                ]);
            }

            return $recipe;
        });

        return response()->json([
            'success' => true,
            'message' => 'Recipe created successfully',
            'data' => $this->present($recipe->load('ingredients.ingredient:id,name,sku')),
        ], 201);
    }

    public function update(Request $request, Recipe $recipe)
    {
        $this->assertRecipeInActiveBusiness($recipe);

        $data = $this->validateRecipe($request);

        $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        foreach ($data['ingredients'] ?? [] as $ing) {
            $this->assertProductIdInActiveBusiness((int) $ing['product_id']);
        }

        DB::transaction(function () use ($data, $recipe) {
            $recipe->update([
                'product_id' => $data['product_id'],
                'name' => $data['name'],
                'yield_qty' => $data['yield_qty'] ?? 1,
                'cost' => $data['cost'] ?? 0,
            ]);

            if (array_key_exists('ingredients', $data)) {
                $recipe->ingredients()->delete();
                foreach ($data['ingredients'] as $ing) {
                    RecipeIngredient::create([
                        'recipe_id' => $recipe->id,
                        'ingredient_product_id' => $ing['product_id'],
                        'qty' => $ing['qty'],
                        'unit' => $ing['unit'] ?? 'unit',
                    ]);
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Recipe updated successfully',
            'data' => $this->present($recipe->fresh()->load('ingredients.ingredient:id,name,sku')),
        ]);
    }

    public function destroy(Recipe $recipe)
    {
        $this->assertRecipeInActiveBusiness($recipe);
        $recipe->delete();

        return response()->json([
            'success' => true,
            'message' => 'Recipe deleted successfully',
        ]);
    }

    /**
     * Bulk recipe actions (admin). Recipes have no business_type column — scope
     * through the linked product. Supported: delete, edit (name / yield_qty /
     * cost).
     */
    public function bulkRecipes(Request $request)
    {
        $query = Recipe::query()
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()));

        return $this->bulkAction($request, $query, [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'name' => ['type' => 'string'],
                'yield_qty' => ['type' => 'number'],
                'cost' => ['type' => 'number'],
            ]),
        ], 'recipes', null);
    }

    /**
     * Produce a batch: consume ingredient stock, add the produced product stock.
     */
    public function storeProduction(Request $request)
    {
        $data = $request->validate([
            'recipe_id' => 'required|exists:recipes,id',
            'qty_produced' => 'required|numeric|gt:0',
            'produced_at' => 'nullable|date',
        ]);

        $recipe = Recipe::with('ingredients.ingredient')->findOrFail($data['recipe_id']);
        $user = $request->user();
        $branchId = $user->branch_id ?? $request->input('branch_id');

        $batch = $this->bakery->produce(
            $recipe,
            (float) $data['qty_produced'],
            (int) $user->id,
            $branchId,
            $data['produced_at'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Production recorded successfully',
            'data' => $batch->load('recipe:id,name'),
        ], 201);
    }

    /**
     * Production batch history (optionally by date range / recipe).
     */
    public function batches(Request $request)
    {
        $query = ProductionBatch::with('recipe.product:id,name,sku', 'producer:id,name');

        if ($request->has('recipe_id')) {
            $query->where('recipe_id', $request->input('recipe_id'));
        }
        if ($request->has('from')) {
            $query->whereDate('produced_at', '>=', $request->input('from'));
        }
        if ($request->has('to')) {
            $query->whereDate('produced_at', '<=', $request->input('to'));
        }

        $batches = $query->latest('produced_at')->limit(500)->get();

        return response()->json([
            'success' => true,
            'message' => 'Production batches retrieved',
            'data' => $batches->map(fn ($b) => [
                'id' => $b->id,
                'recipe_id' => $b->recipe_id,
                'recipe_name' => $b->recipe?->name,
                'product' => $b->recipe?->product ? ['id' => $b->recipe->product->id, 'name' => $b->recipe->product->name] : null,
                'qty_produced' => $b->qty_produced,
                'cost' => $b->cost,
                'produced_by' => $b->producer?->name,
                'produced_at' => $b->produced_at,
            ])->values(),
        ]);
    }

    /**
     * Daily production plans (list / create / run / status).
     */
    public function plans(Request $request)
    {
        $query = ProductionPlan::with('items.recipe.product:id,name')
            ->where('business_type', Setting::activeBusinessType());

        if ($request->has('date')) {
            $query->whereDate('plan_date', $request->input('date'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Production plans retrieved',
            'data' => $query->orderByDesc('plan_date')->limit(200)->get()
                ->map(fn ($p) => $this->presentPlan($p))->values(),
        ]);
    }

    public function storePlan(Request $request)
    {
        $data = $request->validate([
            'plan_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.recipe_id' => 'required|integer|exists:recipes,id|distinct',
            'items.*.planned_qty' => 'required|numeric|gt:0',
        ]);

        foreach ($data['items'] as $item) {
            $this->assertRecipeInActiveBusiness(Recipe::with('product')->findOrFail($item['recipe_id']));
        }

        $plan = DB::transaction(function () use ($data, $request) {
            $plan = ProductionPlan::create([
                'plan_date' => $data['plan_date'],
                'notes' => $data['notes'] ?? null,
                'status' => 'draft',
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['items'] as $item) {
                $plan->items()->create([
                    'recipe_id' => $item['recipe_id'],
                    'planned_qty' => $item['planned_qty'],
                ]);
            }

            return $plan;
        });

        return response()->json([
            'success' => true,
            'message' => 'Production plan created',
            'data' => $this->presentPlan($plan->load('items.recipe.product:id,name')),
        ], 201);
    }

    public function runPlan(ProductionPlan $plan)
    {
        $this->assertInActiveBusiness($plan);

        $result = $this->bakery->runPlan($plan, (int) request()->user()->id, request()->user()->branch_id);

        return response()->json([
            'success' => true,
            'message' => 'Production plan run — '.$result['produced_items'].' batch(es) created',
            'data' => [
                'batches' => $result['batches'],
                'plan' => $this->presentPlan($plan->fresh('items.recipe.product:id,name')),
            ],
        ]);
    }

    public function planStatus(Request $request, ProductionPlan $plan)
    {
        $this->assertInActiveBusiness($plan);

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', ProductionPlan::STATUSES),
        ]);

        $plan->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Production plan status updated',
            'data' => $this->presentPlan($plan->fresh('items.recipe.product:id,name')),
        ]);
    }

    public function destroyPlan(ProductionPlan $plan)
    {
        $this->assertInActiveBusiness($plan);

        if ($plan->status === 'completed') {
            throw ValidationException::withMessages([
                'plan' => 'A completed plan cannot be deleted.',
            ]);
        }

        $plan->delete();

        return response()->json([
            'success' => true,
            'message' => 'Production plan deleted',
        ]);
    }

    /**
     * Same-day discount rules (list / create / update / destroy).
     */
    public function discountRules()
    {
        $rules = BakeryDiscountRule::with('product:id,name')
            ->where('business_type', Setting::activeBusinessType())
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Discount rules retrieved',
            'data' => $rules->map(fn ($r) => $this->presentRule($r))->values(),
        ]);
    }

    public function storeDiscountRule(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'discount_percent' => 'required|numeric|gt:0|lte:100',
            'applies_after_time' => 'required|date_format:H:i',
            'applies_until_time' => 'nullable|date_format:H:i|after:applies_after_time',
            'is_auto' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        if ($data['product_id'] ?? null) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $rule = BakeryDiscountRule::create([
            'product_id' => $data['product_id'] ?? null,
            'discount_percent' => $data['discount_percent'],
            'applies_after_time' => $data['applies_after_time'],
            'applies_until_time' => $data['applies_until_time'] ?? null,
            'is_auto' => $data['is_auto'] ?? true,
            'is_active' => $data['is_active'] ?? true,
            'business_type' => Setting::activeBusinessType(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Discount rule created',
            'data' => $this->presentRule($rule),
        ], 201);
    }

    public function updateDiscountRule(Request $request, BakeryDiscountRule $rule)
    {
        $this->assertInActiveBusiness($rule);

        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'discount_percent' => 'required|numeric|gt:0|lte:100',
            'applies_after_time' => 'required|date_format:H:i',
            'applies_until_time' => 'nullable|date_format:H:i|after:applies_after_time',
            'is_auto' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        if ($data['product_id'] ?? null) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $rule->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Discount rule updated',
            'data' => $this->presentRule($rule->fresh()),
        ]);
    }

    public function destroyDiscountRule(BakeryDiscountRule $rule)
    {
        $this->assertInActiveBusiness($rule);
        $rule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Discount rule deleted',
        ]);
    }

    /**
     * The effective (discounted) selling price for a product at the current
     * time of day, so the POS can show the end-of-day price.
     */
    public function effectivePrice(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        return response()->json([
            'success' => true,
            'message' => 'Effective price computed',
            'data' => $this->bakery->effectivePrice($product),
        ]);
    }

    /**
     * Recipes carry no business_type column — ownership is derived from the
     * linked finished product (the same rule the bulk recipe action scopes
     * by). A missing/soft-deleted product is treated as belonging.
     */
    private function assertRecipeInActiveBusiness(Recipe $recipe): void
    {
        $product = $recipe->product;

        if ($product !== null) {
            $this->assertProductInActiveBusiness($product);
        }
    }

    private function presentPlan(ProductionPlan $p): array
    {
        return [
            'id' => $p->id,
            'plan_date' => $p->plan_date?->toDateString(),
            'status' => $p->status,
            'notes' => $p->notes,
            'is_complete' => $p->isComplete(),
            'items' => $p->items->map(fn ($i) => [
                'recipe_id' => $i->recipe_id,
                'recipe_name' => $i->recipe?->name,
                'product' => $i->recipe?->product ? ['id' => $i->recipe->product->id, 'name' => $i->recipe->product->name] : null,
                'planned_qty' => $i->planned_qty,
                'produced_qty' => $i->produced_qty,
            ])->values(),
        ];
    }

    private function presentRule(BakeryDiscountRule $r): array
    {
        return [
            'id' => $r->id,
            'product_id' => $r->product_id,
            'product' => $r->relationLoaded('product') && $r->product ? ['id' => $r->product->id, 'name' => $r->product->name] : null,
            'discount_percent' => $r->discount_percent,
            'applies_after_time' => $r->applies_after_time?->format('H:i'),
            'applies_until_time' => $r->applies_until_time?->format('H:i'),
            'is_auto' => (bool) $r->is_auto,
            'is_active' => (bool) $r->is_active,
        ];
    }

    private function validateRecipe(Request $request): array
    {
        return $request->validate([
            'product_id' => 'required|exists:products,id',
            'name' => 'required|string|max:150',
            'yield_qty' => 'nullable|numeric|gt:0',
            'cost' => 'nullable|numeric|min:0',
            'ingredients' => 'nullable|array|min:1',
            'ingredients.*.product_id' => 'required|exists:products,id|distinct',
            'ingredients.*.qty' => 'required|numeric|gt:0',
            'ingredients.*.unit' => 'nullable|string|max:30',
        ]);
    }

    private function present(Recipe $r): array
    {
        return [
            'id' => $r->id,
            'product_id' => $r->product_id,
            'product' => $r->product ? ['id' => $r->product->id, 'name' => $r->product->name, 'sku' => $r->product->sku] : null,
            'name' => $r->name,
            'yield_qty' => $r->yield_qty,
            'cost' => $r->cost,
            'ingredients_count' => $r->ingredients_count ?? $r->ingredients->count(),
            'ingredients' => $r->ingredients->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->ingredient_product_id,
                'ingredient' => $i->relationLoaded('ingredient') ? ['id' => $i->ingredient->id, 'name' => $i->ingredient->name, 'sku' => $i->ingredient->sku] : null,
                'qty' => $i->qty,
                'unit' => $i->unit,
            ])->values(),
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
