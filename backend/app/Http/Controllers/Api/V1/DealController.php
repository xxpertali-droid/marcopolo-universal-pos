<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DealController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function index(Request $request)
    {
        $query = Deal::with('items.product:id,name,sku')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->has('active_only')) {
            $query->where('is_active', true);
        }

        $deals = $query->orderBy('sort_order')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Deals retrieved',
            'data' => $deals->map(fn ($d) => $this->present($d))->values(),
        ]);
    }

    public function show(Deal $deal)
    {
        $this->assertInActiveBusiness($deal);

        return response()->json([
            'success' => true,
            'message' => 'Deal retrieved',
            'data' => $this->present($deal->load('items.product:id,name,sku,unit_price,selling_price')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateDeal($request);

        foreach ($data['items'] ?? [] as $item) {
            $this->assertProductIdInActiveBusiness((int) $item['product_id']);
        }

        $deal = Deal::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'business_type' => Setting::activeBusinessType(),
            'is_active' => $data['is_active'] ?? true,
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
            'image' => $data['image'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        $this->syncItems($deal, $data['items'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Deal created',
            'data' => $this->present($deal->load('items.product:id,name,sku')),
        ], 201);
    }

    public function update(Request $request, Deal $deal)
    {
        $this->assertInActiveBusiness($deal);

        $data = $this->validateDeal($request, $deal->id);

        foreach ($data['items'] ?? [] as $item) {
            $this->assertProductIdInActiveBusiness((int) $item['product_id']);
        }

        $deal->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'is_active' => $data['is_active'] ?? true,
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
            'image' => $data['image'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        if (array_key_exists('items', $data)) {
            $this->syncItems($deal, $data['items']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Deal updated',
            'data' => $this->present($deal->fresh()->load('items.product:id,name,sku')),
        ]);
    }

    public function destroy(Deal $deal)
    {
        $this->assertInActiveBusiness($deal);

        $deal->delete();

        return response()->json([
            'success' => true,
            'message' => 'Deal deleted',
        ]);
    }

    /**
     * Bulk deal actions (admin only). Scoped to the active business type.
     * Supported actions: delete, activate, deactivate, edit.
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Deal::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $rows->each->update(['is_active' => true])->count(),
            'deactivate' => fn (Collection $rows) => $rows->each->update(['is_active' => false])->count(),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'price' => ['type' => 'number'],
                'is_active' => ['type' => 'bool'],
                'sort_order' => ['type' => 'number'],
            ]),
        ], 'deals');
    }

    private function syncItems(Deal $deal, array $items): void
    {
        $deal->items()->delete();
        foreach ($items as $item) {
            $deal->items()->create([
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'] ?? 1,
            ]);
        }
    }

    private function validateDeal(Request $request, ?int $exceptId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('deals', 'name')
                ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType()))
                ->ignore($exceptId)],
            'description' => 'nullable|string|max:1000',
            'price' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'valid_from' => 'nullable|date',
            'valid_to' => 'nullable|date|after_or_equal:valid_from',
            'image' => 'nullable|string|max:255',
            'sort_order' => 'nullable|integer|min:0',
            'items' => 'nullable|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id|distinct',
            'items.*.quantity' => 'nullable|numeric|gt:0',
        ]);
    }

    private function present(Deal $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'description' => $d->description,
            'price' => $d->price,
            'is_active' => (bool) $d->is_active,
            'is_valid' => $d->isCurrentlyValid(),
            'valid_from' => $d->valid_from,
            'valid_to' => $d->valid_to,
            'image' => $d->image,
            'sort_order' => $d->sort_order,
            'items' => $d->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'product' => $i->product ? ['id' => $i->product->id, 'name' => $i->product->name, 'sku' => $i->product->sku] : null,
                'quantity' => $i->quantity,
            ])->values(),
        ];
    }
}
