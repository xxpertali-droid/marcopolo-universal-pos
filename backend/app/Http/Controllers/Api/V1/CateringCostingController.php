<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventCost;
use App\Models\CateringEventRecipe;
use App\Models\Recipe;
use App\Services\CateringCostingService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Event costing: manual cost lines (ingredient / production / labour /
 * transportation / equipment / packaging / additional), recipe lines scaled by
 * guest count, and the computed cost breakdown + profitability.
 */
class CateringCostingController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEventCost::query()
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->input('category')))
            ->orderByDesc('created_at');

        return response()->json(['success' => true, 'data' => $query->limit(300)->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'category' => ['required', Rule::in(CateringEventCost::CATEGORIES)],
            'description' => 'nullable|string|max:255',
            'amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $cost = CateringEventCost::create($data);

        return response()->json(['success' => true, 'message' => 'Cost line added', 'data' => $cost], 201);
    }

    public function update(Request $request, CateringEventCost $cateringEventCost)
    {
        $this->assertInActiveBusiness($cateringEventCost->event);

        $data = $request->validate([
            'category' => ['sometimes', 'required', Rule::in(CateringEventCost::CATEGORIES)],
            'description' => 'nullable|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $cateringEventCost->update($data);

        return response()->json(['success' => true, 'message' => 'Cost line updated', 'data' => $cateringEventCost->fresh()]);
    }

    public function destroy(CateringEventCost $cateringEventCost)
    {
        $this->assertInActiveBusiness($cateringEventCost->event);

        $cateringEventCost->delete();

        return response()->json(['success' => true, 'message' => 'Cost line removed']);
    }

    /**
     * Full costing breakdown + profitability for an event.
     */
    public function breakdown(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $service = app(CateringCostingService::class);
        $breakdown = $service->breakdown($cateringEvent);

        return response()->json([
            'success' => true,
            'data' => array_merge($breakdown, [
                'event_id' => $cateringEvent->id,
                'guests' => (int) $cateringEvent->guests,
                'total' => (float) $cateringEvent->total,
                'ingredient_needs' => $service->ingredientNeeds($cateringEvent),
                'cost_lines' => $cateringEvent->costLines()->get(),
            ]),
        ]);
    }

    public function recipeLines(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $lines = $cateringEvent->recipeLines()->with('recipe:id,name,yield_qty,cost')->get();

        return response()->json(['success' => true, 'data' => $lines->map(fn ($r) => $this->presentRecipe($r))->values()]);
    }

    /**
     * Add a recipe line to an event, scaled to the event's guest count.
     */
    public function storeRecipeLine(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $request->validate([
            'recipe_id' => 'nullable|integer|exists:recipes,id',
            'name' => 'nullable|string|max:150',
            'yield_qty' => 'nullable|numeric|min:0',
            'guests' => 'nullable|integer|min:0',
            'unit_price' => 'nullable|numeric|min:0',
        ]);

        $recipe = ! empty($data['recipe_id']) ? Recipe::with('product')->find($data['recipe_id']) : null;
        $yield = (float) ($data['yield_qty'] ?? $recipe?->yield_qty ?? 1);
        $guests = (int) ($data['guests'] ?? $cateringEvent->guests ?? 0);
        $batches = $yield > 0 ? round($guests / $yield, 2) : 0;

        $line = CateringEventRecipe::create([
            'catering_event_id' => $cateringEvent->id,
            'recipe_id' => $recipe?->id,
            'product_id' => $recipe?->product_id,
            'name' => $data['name'] ?? $recipe?->name ?? 'Recipe',
            'yield_qty' => $yield,
            'guests' => $guests,
            'batches' => $batches,
            'unit_price' => $data['unit_price'] ?? (float) ($recipe?->product?->selling_price ?? 0),
        ]);

        return response()->json(['success' => true, 'message' => 'Recipe line added', 'data' => $this->presentRecipe($line->load('recipe:id,name,yield_qty,cost'))], 201);
    }

    public function destroyRecipeLine(CateringEventRecipe $cateringEventRecipe)
    {
        $this->assertInActiveBusiness($cateringEventRecipe->event);

        $cateringEventRecipe->delete();

        return response()->json(['success' => true, 'message' => 'Recipe line removed']);
    }

    private function presentRecipe(CateringEventRecipe $r): array
    {
        return [
            'id' => $r->id,
            'catering_event_id' => $r->catering_event_id,
            'recipe_id' => $r->recipe_id,
            'name' => $r->name,
            'yield_qty' => (float) $r->yield_qty,
            'guests' => $r->guests,
            'batches' => (float) $r->batches,
            'unit_price' => (float) $r->unit_price,
            'ingredient_cost' => $r->recipe ? $r->recipe->costFor((int) $r->guests) : 0.0,
        ];
    }
}
