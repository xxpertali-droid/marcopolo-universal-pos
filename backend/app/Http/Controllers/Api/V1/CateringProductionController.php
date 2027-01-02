<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringConsumption;
use App\Models\CateringEvent;
use App\Models\CateringEventReservation;
use App\Models\CateringLeftover;
use App\Models\CateringProductionItem;
use App\Models\CateringProductionPlan;
use App\Models\Product;
use App\Models\Recipe;
use App\Services\CateringCostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Catering production planning, ingredient reservation, food consumption and
 * leftover tracking.
 *
 * Reservations hold stock for an event without deducting it. Consumption is
 * what actually deducts stock — and it is guarded by the event's
 * `stock_deducted_at` stamp so a single event can never deduct stock twice,
 * no matter how many times completion/consumption is triggered.
 */
class CateringProductionController extends Controller
{
    use GuardsBusinessType;

    // ---------- Production plans ----------

    public function index(Request $request)
    {
        $query = CateringProductionPlan::with('items')
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when(! $request->filled('catering_event_id'), function ($q) {
                $q->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()));
            })
            ->orderByDesc('production_date');

        return response()->json([
            'success' => true,
            'data' => $query->get()->map(fn ($p) => $this->presentPlan($p))->values(),
        ]);
    }

    public function show(CateringProductionPlan $cateringProductionPlan)
    {
        $this->assertInActiveBusiness($cateringProductionPlan->event);

        return response()->json(['success' => true, 'data' => $this->presentPlan($cateringProductionPlan->load('items'))]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'production_date' => 'nullable|date',
            'status' => ['nullable', Rule::in(CateringProductionPlan::STATUSES)],
            'notes' => 'nullable|string|max:500',
            'generate' => 'nullable|boolean',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $plan = CateringProductionPlan::create([
            'catering_event_id' => $event->id,
            'business_type' => $event->business_type,
            'production_date' => $data['production_date'] ?? $event->event_date,
            'status' => $data['status'] ?? 'draft',
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        if ($request->boolean('generate', true)) {
            $this->generateItems($plan, $event);
        }

        return response()->json([
            'success' => true,
            'message' => 'Production plan created',
            'data' => $this->presentPlan($plan->fresh('items')),
        ], 201);
    }

    public function update(Request $request, CateringProductionPlan $cateringProductionPlan)
    {
        $this->assertInActiveBusiness($cateringProductionPlan->event);

        $data = $request->validate([
            'production_date' => 'nullable|date',
            'status' => ['nullable', Rule::in(CateringProductionPlan::STATUSES)],
            'notes' => 'nullable|string|max:500',
        ]);

        $cateringProductionPlan->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Production plan updated',
            'data' => $this->presentPlan($cateringProductionPlan->fresh('items')),
        ]);
    }

    public function destroy(CateringProductionPlan $cateringProductionPlan)
    {
        $this->assertInActiveBusiness($cateringProductionPlan->event);

        $cateringProductionPlan->delete();

        return response()->json(['success' => true, 'message' => 'Production plan removed']);
    }

    /**
     * (Re)build the plan's items from the event menu + scaled recipes.
     */
    public function generate(CateringProductionPlan $cateringProductionPlan)
    {
        $this->assertInActiveBusiness($cateringProductionPlan->event);

        $this->generateItems($cateringProductionPlan, $cateringProductionPlan->event, true);

        return response()->json([
            'success' => true,
            'message' => 'Production items generated',
            'data' => $this->presentPlan($cateringProductionPlan->fresh('items')),
        ]);
    }

    public function updateItem(Request $request, CateringProductionItem $cateringProductionItem)
    {
        $plan = $cateringProductionItem->plan;
        $this->assertInActiveBusiness($plan->event);

        $data = $request->validate([
            'planned_qty' => 'nullable|numeric|min:0',
            'produced_qty' => 'nullable|numeric|min:0',
            'unit_cost' => 'nullable|numeric|min:0',
        ]);

        $cateringProductionItem->update($data);

        return response()->json(['success' => true, 'message' => 'Production item updated', 'data' => $cateringProductionItem->fresh()]);
    }

    public function complete(CateringProductionPlan $cateringProductionPlan)
    {
        $this->assertInActiveBusiness($cateringProductionPlan->event);

        $cateringProductionPlan->update(['status' => 'completed']);

        return response()->json([
            'success' => true,
            'message' => 'Production plan completed',
            'data' => $this->presentPlan($cateringProductionPlan->fresh('items')),
        ]);
    }

    // ---------- Ingredient reservations ----------

    public function reservations(Request $request)
    {
        $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
        $this->assertInActiveBusiness($event);

        $items = $event->reservations()->with('product:id,name,unit')->get()->map(fn ($r) => [
            'id' => $r->id,
            'product_id' => $r->product_id,
            'name' => $r->product?->name,
            'unit' => $r->product?->unit,
            'quantity' => (float) $r->quantity,
            'status' => $r->status,
        ]);

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * Reserve ingredients for an event. Idempotent: an existing reservation is
     * replaced. Availability is checked against stock minus OTHER events'
     * active reservations, so two events never promise the same units.
     */
    public function reserve(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        if (in_array($cateringEvent->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['status' => 'Cannot reserve ingredients for a terminal event.']);
        }

        $branchId = $data['branch_id'] ?? $request->user()?->branch_id;
        $needs = app(CateringCostingService::class)->ingredientNeeds($cateringEvent);

        try {
            $created = DB::transaction(function () use ($cateringEvent, $needs, $branchId) {
                $existing = $cateringEvent->reservations()->where('status', 'reserved')->get();
                $otherReserved = $this->reservedByOthers($cateringEvent->id, $branchId);

                $products = Product::whereIn('id', array_column($needs, 'product_id'))->get()->keyBy('id');

                foreach ($needs as $need) {
                    $product = $products->get($need['product_id']);
                    if (! $product) {
                        continue;
                    }
                    if (! $product->tracksStock()) {
                        continue;
                    }
                    $available = $product->availableAt($branchId) - (float) ($otherReserved[$need['product_id']] ?? 0);
                    if ($available < $need['quantity']) {
                        throw ValidationException::withMessages([
                            'reservations' => "Insufficient stock for {$product->name}: need {$need['quantity']} {$product->unit}, available {$available}.",
                        ]);
                    }
                }

                $cateringEvent->reservations()->where('status', 'reserved')->update(['status' => 'released']);
                $cateringEvent->reservations()->where('status', 'released')->delete();

                $rows = [];
                foreach ($needs as $need) {
                    $rows[] = CateringEventReservation::create([
                        'catering_event_id' => $cateringEvent->id,
                        'product_id' => $need['product_id'],
                        'branch_id' => $branchId,
                        'quantity' => $need['quantity'],
                        'status' => 'reserved',
                    ]);
                }

                return $rows;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ingredients reserved',
            'data' => array_map(fn ($r) => ['id' => $r->id, 'product_id' => $r->product_id, 'quantity' => (float) $r->quantity], $created),
        ], 201);
    }

    public function releaseReservations(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $cateringEvent->reservations()->where('status', 'reserved')->update(['status' => 'released']);

        return response()->json(['success' => true, 'message' => 'Reservations released']);
    }

    /**
     * Consume reserved ingredients: deduct stock exactly once for the event.
     */
    public function consumeReservations(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $userId = $request->user()?->id;
        $deducted = $this->deductEventStock($cateringEvent, $userId);

        return response()->json([
            'success' => true,
            'message' => $deducted ? 'Reserved ingredients consumed' : 'Stock already deducted for this event',
            'data' => ['deducted' => $deducted],
        ]);
    }

    // ---------- Food consumption ----------

    public function consumptions(Request $request)
    {
        $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
        $this->assertInActiveBusiness($event);

        return response()->json([
            'success' => true,
            'data' => $event->consumptions()->latest()->get()->map(fn ($c) => $this->presentConsumption($c))->values(),
        ]);
    }

    public function storeConsumption(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'product_id' => 'nullable|integer|exists:products,id',
            'name' => 'nullable|string|max:150',
            'planned_qty' => 'nullable|numeric|min:0',
            'consumed_qty' => 'required|numeric|min:0',
            'unit' => 'nullable|string|max:30',
            'unit_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $product = ! empty($data['product_id']) ? Product::find($data['product_id']) : null;
        $unitCost = (float) ($data['unit_cost'] ?? $product?->purchase_price ?? 0);
        $consumed = (float) $data['consumed_qty'];

        $row = CateringConsumption::create([
            'catering_event_id' => $event->id,
            'product_id' => $data['product_id'] ?? null,
            'name' => $data['name'] ?? $product?->name ?? 'Consumption',
            'planned_qty' => $data['planned_qty'] ?? 0,
            'consumed_qty' => $consumed,
            'unit' => $data['unit'] ?? $product?->unit ?? 'pc',
            'unit_cost' => $unitCost,
            'total_cost' => round($unitCost * $consumed, 2),
            'recorded_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['success' => true, 'message' => 'Consumption recorded', 'data' => $this->presentConsumption($row)], 201);
    }

    public function destroyConsumption(CateringConsumption $cateringConsumption)
    {
        $this->assertInActiveBusiness($cateringConsumption->event);

        $cateringConsumption->delete();

        return response()->json(['success' => true, 'message' => 'Consumption removed']);
    }

    // ---------- Leftovers ----------

    public function leftovers(Request $request)
    {
        $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
        $this->assertInActiveBusiness($event);

        return response()->json(['success' => true, 'data' => $event->leftovers()->latest()->get()]);
    }

    public function storeLeftover(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'product_id' => 'nullable|integer|exists:products,id',
            'name' => 'nullable|string|max:150',
            'quantity' => 'required|numeric|min:0',
            'unit' => 'nullable|string|max:30',
            'disposition' => ['nullable', Rule::in(CateringLeftover::DISPOSITIONS)],
            'value' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $row = CateringLeftover::create([
            'catering_event_id' => $event->id,
            'product_id' => $data['product_id'] ?? null,
            'name' => $data['name'] ?? 'Leftover',
            'quantity' => $data['quantity'],
            'unit' => $data['unit'] ?? 'pc',
            'disposition' => $data['disposition'] ?? 'discarded',
            'value' => $data['value'] ?? 0,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['success' => true, 'message' => 'Leftover recorded', 'data' => $row], 201);
    }

    public function destroyLeftover(CateringLeftover $cateringLeftover)
    {
        $this->assertInActiveBusiness($cateringLeftover->event);

        $cateringLeftover->delete();

        return response()->json(['success' => true, 'message' => 'Leftover removed']);
    }

    // ---------- Helpers ----------

    /**
     * Deduct the event's menu stock exactly once. Returns true when a deduction
     * happened, false when the event had already deducted (or had no menu).
     */
    public function deductEventStock(CateringEvent $event, ?int $userId): bool
    {
        return DB::transaction(function () use ($event, $userId) {
            $locked = CateringEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($locked->stock_deducted_at !== null) {
                return false;
            }

            $menu = $locked->menu ?? [];
            if (empty($menu)) {
                $locked->update(['stock_deducted_at' => now()]);
                return false;
            }

            $branchId = $userId ? \App\Models\User::whereKey($userId)->value('branch_id') : null;

            foreach ($menu as $line) {
                $product = Product::find($line['product_id'] ?? null);
                $qty = (int) ($line['quantity'] ?? 0);
                if (! $product || $qty < 1) {
                    continue;
                }
                if ($product->tracksStock()) {
                    $product->adjustStock(-$qty, 'sale', 'Catering event #'.$locked->id, $userId, $branchId);
                }
            }

            $locked->update(['stock_deducted_at' => now()]);
            $locked->reservations()->where('status', 'reserved')->update(['status' => 'consumed']);

            return true;
        });
    }

    private function reservedByOthers(int $eventId, ?int $branchId): array
    {
        return CateringEventReservation::where('status', 'reserved')
            ->where('catering_event_id', '!=', $eventId)
            ->when($branchId, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    private function generateItems(CateringProductionPlan $plan, CateringEvent $event, bool $replace = false): void
    {
        if ($replace) {
            $plan->items()->delete();
        }

        $rows = [];

        foreach ((array) ($event->menu ?? []) as $line) {
            $product = Product::find($line['product_id'] ?? null);
            if (! $product) {
                continue;
            }
            $qty = (float) ($line['quantity'] ?? 0);
            $recipe = Recipe::where('product_id', $product->id)->where('is_active', true)->first();
            $rows[] = [
                'recipe_id' => $recipe?->id,
                'product_id' => $product->id,
                'name' => $line['name'] ?? $product->name,
                'planned_qty' => $qty,
                'produced_qty' => 0,
                'unit' => $product->unit ?? 'pc',
                'unit_cost' => $recipe ? $recipe->costFor(1) : (float) $product->purchase_price,
            ];
        }

        foreach ($event->recipeLines()->with('recipe')->get() as $line) {
            $recipe = $line->recipe;
            $guests = (int) $line->guests;
            $rows[] = [
                'recipe_id' => $recipe?->id,
                'product_id' => $recipe?->product_id,
                'name' => $line->name,
                'planned_qty' => $guests,
                'produced_qty' => 0,
                'unit' => 'portion',
                'unit_cost' => $recipe ? $recipe->unitCost() : 0,
            ];
        }

        foreach ($rows as $row) {
            $plan->items()->create($row);
        }
    }

    private function presentPlan(CateringProductionPlan $p): array
    {
        return [
            'id' => $p->id,
            'catering_event_id' => $p->catering_event_id,
            'production_date' => $p->production_date?->toDateString(),
            'status' => $p->status,
            'notes' => $p->notes,
            'items' => $p->items->map(fn ($i) => [
                'id' => $i->id,
                'recipe_id' => $i->recipe_id,
                'product_id' => $i->product_id,
                'name' => $i->name,
                'planned_qty' => (float) $i->planned_qty,
                'produced_qty' => (float) $i->produced_qty,
                'unit' => $i->unit,
                'unit_cost' => (float) $i->unit_cost,
            ])->values(),
        ];
    }

    private function presentConsumption(CateringConsumption $c): array
    {
        return [
            'id' => $c->id,
            'catering_event_id' => $c->catering_event_id,
            'product_id' => $c->product_id,
            'name' => $c->name,
            'planned_qty' => (float) $c->planned_qty,
            'consumed_qty' => (float) $c->consumed_qty,
            'unit' => $c->unit,
            'unit_cost' => (float) $c->unit_cost,
            'total_cost' => (float) $c->total_cost,
            'recorded_at' => $c->recorded_at?->toISOString(),
            'notes' => $c->notes,
        ];
    }
}
