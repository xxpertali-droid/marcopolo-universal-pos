<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\ProductionOrder;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionIngredient;
use App\Models\Setting;
use App\Services\ProductionEngineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bakery production engine API: production orders, the stage workflow,
 * ingredient availability/reservation, consumption, wastage, completion and
 * recipe versions. Every route is gated by the `batch_production` module
 * (bakery-only) or the shared `recipes` module.
 */
class BakeryProductionController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private ProductionEngineService $engine) {}

    // ---- Production orders -------------------------------------------------

    public function index(Request $request)
    {
        $query = ProductionOrder::with('recipe:id,name', 'product:id,name', 'oven:id,name', 'creator:id,name')
            ->where('business_type', Setting::activeBusinessType());

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('from')) {
            $query->whereDate('scheduled_date', '>=', $request->string('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('scheduled_date', '<=', $request->string('to'));
        }
        if ($request->filled('recipe_id')) {
            $query->where('recipe_id', $request->integer('recipe_id'));
        }

        $rows = $query->latest('id')->limit(200)->get();

        return response()->json([
            'success' => true,
            'message' => 'Production orders retrieved',
            'data' => $rows->map(fn ($o) => $this->present($o))->values(),
        ]);
    }

    public function show(ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $productionOrder->load(
            'recipe:id,name,yield_qty,labour_minutes,packaging_cost,shelf_life_days',
            'recipeVersion:id,version_number',
            'product:id,name,sku,selling_price,stock_quantity',
            'oven:id,name',
            'creator:id,name',
            'items.ingredient:id,name,sku,purchase_price,stock_quantity',
            'stages.oven:id,name',
            'reservations.ingredient:id,name',
            'consumptions.ingredient:id,name',
            'wastages.ingredient:id,name',
            'batch',
            'cost',
            'cakeOrder:id,order_number,customer_name,delivery_date'
        );

        return response()->json([
            'success' => true,
            'message' => 'Production order retrieved',
            'data' => array_merge($this->present($productionOrder), [
                'availability' => $this->engine->availability($productionOrder),
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'recipe_id' => 'required|integer|exists:recipes,id',
            'planned_qty' => 'required|numeric|gt:0',
            'oven_id' => 'nullable|integer|exists:ovens,id',
            'scheduled_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'source_cake_order_id' => 'nullable|integer|exists:cake_orders,id',
        ]);

        $recipe = Recipe::findOrFail($data['recipe_id']);
        $this->assertProductIdInActiveBusiness((int) $recipe->product_id);

        $order = $this->engine->createOrder(
            $recipe,
            (float) $data['planned_qty'],
            (int) $request->user()->id,
            [
                'oven_id' => $data['oven_id'] ?? null,
                'scheduled_date' => $data['scheduled_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'source_cake_order_id' => $data['source_cake_order_id'] ?? null,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Production order created',
            'data' => $this->present($order->fresh(['recipe:id,name', 'product:id,name', 'oven:id,name', 'items.ingredient:id,name'])),
        ], 201);
    }

    public function availability(ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);

        return response()->json([
            'success' => true,
            'message' => 'Ingredient availability computed',
            'data' => $this->engine->availability($productionOrder),
        ]);
    }

    public function reserve(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $order = $this->engine->reserve($productionOrder, (int) $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Ingredients reserved',
            'data' => $this->present($order->load('items.ingredient:id,name')),
        ]);
    }

    public function release(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $order = $this->engine->releaseReservations($productionOrder);

        return response()->json([
            'success' => true,
            'message' => 'Reservations released',
            'data' => $this->present($order),
        ]);
    }

    public function start(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate(['oven_id' => 'nullable|integer|exists:ovens,id']);

        $order = $this->engine->start($productionOrder, (int) $request->user()->id, $data['oven_id'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Production started',
            'data' => $this->present($order->load('stages')),
        ]);
    }

    public function stage(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate([
            'stage' => 'required|in:'.implode(',', ProductionOrder::STAGES),
            'oven_id' => 'nullable|integer|exists:ovens,id',
            'temperature_c' => 'nullable|numeric|min:0|max:1000',
            'duration_minutes' => 'nullable|integer|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $stage = $this->engine->advanceStage(
            $productionOrder,
            $data['stage'],
            (int) $request->user()->id,
            $data
        );

        return response()->json([
            'success' => true,
            'message' => 'Production stage recorded',
            'data' => [
                'stage' => $stage,
                'order' => $this->present($productionOrder->fresh('stages')),
            ],
        ]);
    }

    public function consume(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate([
            'actuals' => 'nullable|array',
            'actuals.*' => 'numeric|min:0',
        ]);

        $actuals = [];
        foreach ($data['actuals'] ?? [] as $productId => $qty) {
            $actuals[(string) $productId] = (float) $qty;
        }

        $order = $this->engine->consume(
            $productionOrder,
            $actuals,
            (int) $request->user()->id,
            $request->user()->branch_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Ingredient consumption recorded',
            'data' => $this->present($order->load('consumptions.ingredient:id,name')),
        ]);
    }

    public function wastage(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate([
            'ingredient_product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|gt:0',
            'reason' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:500',
        ]);

        $this->assertProductIdInActiveBusiness((int) $data['ingredient_product_id']);

        $wastage = $this->engine->recordWastage(
            $productionOrder,
            (int) $data['ingredient_product_id'],
            (float) $data['quantity'],
            $data['reason'] ?? null,
            (int) $request->user()->id,
            $request->user()->branch_id,
            $data['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Production wastage recorded',
            'data' => $wastage,
        ], 201);
    }

    public function complete(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate([
            'actual_yield' => 'required|numeric|min:0',
            'labour_rate' => 'nullable|numeric|min:0',
            'expiry_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $order = $this->engine->complete(
            $productionOrder,
            (float) $data['actual_yield'],
            (int) $request->user()->id,
            $request->user()->branch_id,
            array_filter([
                'labour_rate' => $data['labour_rate'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
            ], fn ($v) => $v !== null)
        );

        return response()->json([
            'success' => true,
            'message' => 'Production completed',
            'data' => $this->present($order->load('batch', 'cost', 'product:id,name,stock_quantity')),
        ]);
    }

    public function fail(Request $request, ProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        $order = $this->engine->fail($productionOrder, (int) $request->user()->id, $data['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Production order marked failed',
            'data' => $this->present($order),
        ]);
    }

    // ---- Recipe versions ---------------------------------------------------

    public function versions(Recipe $recipe)
    {
        $this->assertProductIdInActiveBusiness((int) $recipe->product_id);

        $versions = $recipe->versions()
            ->with('ingredients.ingredient:id,name,sku', 'creator:id,name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Recipe versions retrieved',
            'data' => [
                'current_version_id' => $recipe->current_version_id,
                'versions' => $versions->map(fn ($v) => $this->presentVersion($v))->values(),
            ],
        ]);
    }

    public function storeVersion(Request $request, Recipe $recipe)
    {
        $this->assertProductIdInActiveBusiness((int) $recipe->product_id);

        $data = $request->validate([
            'notes' => 'nullable|string|max:500',
            'yield_qty' => 'nullable|numeric|gt:0',
            'cost' => 'nullable|numeric|min:0',
            'shelf_life_days' => 'nullable|integer|min:0|max:3650',
            'packaging_cost' => 'nullable|numeric|min:0',
            'labour_minutes' => 'nullable|integer|min:0',
            'make_current' => 'nullable|boolean',
            'ingredients' => 'nullable|array|min:1',
            'ingredients.*.product_id' => 'required|exists:products,id|distinct',
            'ingredients.*.qty' => 'required|numeric|gt:0',
            'ingredients.*.unit' => 'nullable|string|max:30',
            'ingredients.*.wastage_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        foreach ($data['ingredients'] ?? [] as $ing) {
            $this->assertProductIdInActiveBusiness((int) $ing['product_id']);
        }

        $version = DB::transaction(function () use ($recipe, $data, $request) {
            $next = (int) $recipe->versions()->max('version_number') + 1;

            $version = RecipeVersion::create([
                'recipe_id' => $recipe->id,
                'version_number' => $next,
                'notes' => $data['notes'] ?? null,
                'yield_qty' => $data['yield_qty'] ?? $recipe->yield_qty,
                'cost' => $data['cost'] ?? $recipe->cost,
                'shelf_life_days' => $data['shelf_life_days'] ?? $recipe->shelf_life_days,
                'packaging_cost' => $data['packaging_cost'] ?? $recipe->packaging_cost,
                'labour_minutes' => $data['labour_minutes'] ?? $recipe->labour_minutes,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]);

            $ingredients = $data['ingredients'] ?? $recipe->ingredients->map(fn ($i) => [
                'product_id' => $i->ingredient_product_id,
                'qty' => $i->qty,
                'unit' => $i->unit,
                'wastage_percent' => $i->wastage_percent ?? 0,
            ])->all();

            foreach ($ingredients as $ing) {
                RecipeVersionIngredient::create([
                    'recipe_version_id' => $version->id,
                    'ingredient_product_id' => $ing['product_id'],
                    'qty' => $ing['qty'],
                    'unit' => $ing['unit'] ?? 'unit',
                    'wastage_percent' => $ing['wastage_percent'] ?? 0,
                ]);
            }

            if ($data['make_current'] ?? false) {
                $recipe->update(['current_version_id' => $version->id]);
            }

            return $version;
        });

        return response()->json([
            'success' => true,
            'message' => 'Recipe version created',
            'data' => $this->presentVersion($version->load('ingredients.ingredient:id,name,sku', 'creator:id,name')),
        ], 201);
    }

    public function activateVersion(Request $request, Recipe $recipe, RecipeVersion $version)
    {
        $this->assertProductIdInActiveBusiness((int) $recipe->product_id);
        if ((int) $version->recipe_id !== (int) $recipe->id) {
            throw ValidationException::withMessages(['version' => 'This version does not belong to the recipe.']);
        }

        $recipe->update(['current_version_id' => $version->id]);

        return response()->json([
            'success' => true,
            'message' => 'Recipe version activated',
            'data' => $this->presentVersion($version->load('ingredients.ingredient:id,name,sku')),
        ]);
    }

    // ---- Forecast ----------------------------------------------------------

    public function forecast(Request $request)
    {
        $data = $request->validate([
            'recipe_id' => 'required|integer|exists:recipes,id',
            'days' => 'nullable|integer|min:1|max:90',
        ]);

        $recipe = Recipe::with('product:id,name,is_seasonal,season_name')->findOrFail($data['recipe_id']);
        $this->assertProductIdInActiveBusiness((int) $recipe->product_id);

        return response()->json([
            'success' => true,
            'message' => 'Production forecast computed',
            'data' => $this->engine->forecast($recipe, (int) ($data['days'] ?? 14)),
        ]);
    }

    // ---- Presentation ------------------------------------------------------

    private function present(ProductionOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'recipe_id' => $o->recipe_id,
            'recipe_name' => $o->recipe?->name,
            'recipe_version' => $o->recipeVersion?->version_number,
            'product_id' => $o->product_id,
            'product_name' => $o->product?->name,
            'planned_qty' => (float) $o->planned_qty,
            'produced_qty' => (float) $o->produced_qty,
            'actual_yield' => (float) $o->actual_yield,
            'expected_yield' => (float) $o->expected_yield,
            'variance_qty' => (float) $o->variance_qty,
            'variance_percent' => (float) $o->variance_percent,
            'yield_percent' => (float) $o->yield_percent,
            'waste_percent' => (float) $o->waste_percent,
            'ingredient_cost' => (float) $o->ingredient_cost,
            'labour_cost' => (float) $o->labour_cost,
            'overhead_cost' => (float) $o->overhead_cost,
            'packaging_cost' => (float) $o->packaging_cost,
            'total_cost' => (float) $o->total_cost,
            'cost_per_unit' => (float) $o->cost_per_unit,
            'selling_price' => (float) $o->selling_price,
            'gross_profit' => (float) $o->gross_profit,
            'status' => $o->status,
            'stage' => $o->stage,
            'oven' => $o->oven ? ['id' => $o->oven->id, 'name' => $o->oven->name] : null,
            'scheduled_date' => $o->scheduled_date?->toDateString(),
            'started_at' => $o->started_at,
            'completed_at' => $o->completed_at,
            'notes' => $o->notes,
            'source_cake_order_id' => $o->source_cake_order_id,
            'cake_order' => $o->relationLoaded('cakeOrder') && $o->cakeOrder
                ? ['id' => $o->cakeOrder->id, 'order_number' => $o->cakeOrder->order_number, 'customer_name' => $o->cakeOrder->customer_name]
                : null,
            'batch_number' => $o->batch?->batch_number,
            'expiry_date' => $o->batch?->expiry_date?->toDateString(),
            'stages' => $o->relationLoaded('stages') ? $o->stages->map(fn ($s) => [
                'id' => $s->id,
                'stage' => $s->stage,
                'status' => $s->status,
                'started_at' => $s->started_at,
                'completed_at' => $s->completed_at,
                'oven' => $s->relationLoaded('oven') && $s->oven ? $s->oven->name : null,
                'temperature_c' => $s->temperature_c,
                'duration_minutes' => $s->duration_minutes,
                'notes' => $s->notes,
            ])->values() : [],
            'items' => $o->relationLoaded('items') ? $o->items->map(fn ($i) => [
                'id' => $i->id,
                'ingredient_product_id' => $i->ingredient_product_id,
                'ingredient_name' => $i->ingredient?->name,
                'required_qty' => (float) $i->required_qty,
                'reserved_qty' => (float) $i->reserved_qty,
                'consumed_qty' => (float) $i->consumed_qty,
                'wasted_qty' => (float) $i->wasted_qty,
                'unit_cost' => (float) $i->unit_cost,
                'line_cost' => (float) $i->line_cost,
                'unit' => $i->unit,
            ])->values() : [],
            'consumptions' => $o->relationLoaded('consumptions') ? $o->consumptions->map(fn ($c) => [
                'ingredient_product_id' => $c->ingredient_product_id,
                'ingredient_name' => $c->ingredient?->name,
                'planned_qty' => (float) $c->planned_qty,
                'actual_qty' => (float) $c->actual_qty,
                'variance_qty' => (float) $c->variance_qty,
                'unit_cost' => (float) $c->unit_cost,
                'total_cost' => (float) $c->total_cost,
            ])->values() : [],
            'wastages' => $o->relationLoaded('wastages') ? $o->wastages->map(fn ($w) => [
                'id' => $w->id,
                'ingredient_product_id' => $w->ingredient_product_id,
                'ingredient_name' => $w->ingredient?->name,
                'quantity' => (float) $w->quantity,
                'reason' => $w->reason,
                'cost' => (float) $w->cost,
                'notes' => $w->notes,
            ])->values() : [],
            'created_by' => $o->creator?->name,
            'created_at' => $o->created_at,
        ];
    }

    private function presentVersion(RecipeVersion $v): array
    {
        return [
            'id' => $v->id,
            'recipe_id' => $v->recipe_id,
            'version_number' => $v->version_number,
            'notes' => $v->notes,
            'yield_qty' => (float) $v->yield_qty,
            'cost' => (float) $v->cost,
            'shelf_life_days' => $v->shelf_life_days,
            'packaging_cost' => (float) $v->packaging_cost,
            'labour_minutes' => (int) $v->labour_minutes,
            'is_active' => (bool) $v->is_active,
            'ingredients' => $v->relationLoaded('ingredients') ? $v->ingredients->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->ingredient_product_id,
                'ingredient_name' => $i->ingredient?->name,
                'qty' => (float) $i->qty,
                'unit' => $i->unit,
                'wastage_percent' => (float) $i->wastage_percent,
            ])->values() : [],
            'created_by' => $v->creator?->name,
            'created_at' => $v->created_at,
        ];
    }
}
