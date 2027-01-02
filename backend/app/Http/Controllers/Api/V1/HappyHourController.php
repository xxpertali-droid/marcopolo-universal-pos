<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\HappyHour;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HappyHourController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function index(Request $request)
    {
        $query = HappyHour::with('products:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        $hours = $query->orderBy('sort_order')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Happy hours retrieved',
            'data' => $hours->map(fn ($h) => $this->present($h))->values(),
        ]);
    }

    /**
     * Active happy-hour pricing for a set of products at a moment in time.
     * Used by the POS to show the discounted price and by the order path.
     */
    public function active(Request $request)
    {
        $productIds = array_filter(array_map('intval', explode(',', (string) $request->input('product_ids', ''))));
        $at = $request->input('at') ? \Carbon\Carbon::parse($request->input('at')) : now();

        $hours = HappyHour::with('products:id,name')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->get()
            ->filter(fn (HappyHour $h) => $h->isActiveAt($at));

        $discounts = [];
        foreach ($hours as $hour) {
            $ids = $hour->products->pluck('id')->all();
            $targets = $productIds ? array_intersect($productIds, $ids) : $ids;
            foreach ($targets as $pid) {
                $discounts[$pid] = [
                    'happy_hour_id' => $hour->id,
                    'happy_hour_name' => $hour->name,
                    'discount_type' => $hour->discount_type,
                    'discount_value' => (float) $hour->discount_value,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Active happy hours retrieved',
            'data' => ['at' => $at->toIso8601String(), 'discounts' => $discounts],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateHour($request);
        foreach ($data['product_ids'] ?? [] as $pid) {
            $this->assertProductIdInActiveBusiness((int) $pid);
        }

        $hour = HappyHour::create([
            'name' => $data['name'],
            'business_type' => Setting::activeBusinessType(),
            'days' => $data['days'] ?? null,
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'discount_type' => $data['discount_type'] ?? 'percent',
            'discount_value' => $data['discount_value'],
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        $hour->products()->sync($data['product_ids'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Happy hour created',
            'data' => $this->present($hour->load('products:id,name')),
        ], 201);
    }

    public function update(Request $request, HappyHour $happyHour)
    {
        $this->assertInActiveBusiness($happyHour);
        $data = $this->validateHour($request, $happyHour->id);
        foreach ($data['product_ids'] ?? [] as $pid) {
            $this->assertProductIdInActiveBusiness((int) $pid);
        }

        $happyHour->update([
            'name' => $data['name'],
            'days' => $data['days'] ?? null,
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'discount_type' => $data['discount_type'] ?? 'percent',
            'discount_value' => $data['discount_value'],
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        if (array_key_exists('product_ids', $data)) {
            $happyHour->products()->sync($data['product_ids']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Happy hour updated',
            'data' => $this->present($happyHour->fresh('products:id,name')),
        ]);
    }

    public function destroy(HappyHour $happyHour)
    {
        $this->assertInActiveBusiness($happyHour);
        $happyHour->delete();

        return response()->json(['success' => true, 'message' => 'Happy hour deleted']);
    }

    public function bulk(Request $request)
    {
        return $this->bulkAction($request, HappyHour::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $rows->each->update(['is_active' => true])->count(),
            'deactivate' => fn (Collection $rows) => $rows->each->update(['is_active' => false])->count(),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'discount_value' => ['type' => 'number'],
                'is_active' => ['type' => 'bool'],
                'sort_order' => ['type' => 'number'],
            ]),
        ], 'happy hours');
    }

    private function validateHour(Request $request, ?int $exceptId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('happy_hours', 'name')
                ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType()))
                ->ignore($exceptId)],
            'days' => 'nullable|string|max:50',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            'discount_type' => 'nullable|in:percent,fixed',
            'discount_value' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'integer|exists:products,id',
        ]);
    }

    private function present(HappyHour $h): array
    {
        return [
            'id' => $h->id,
            'name' => $h->name,
            'days' => $h->days,
            'start_time' => $h->start_time,
            'end_time' => $h->end_time,
            'discount_type' => $h->discount_type,
            'discount_value' => $h->discount_value,
            'is_active' => (bool) $h->is_active,
            'is_currently_active' => $h->isActiveAt(),
            'sort_order' => $h->sort_order,
            'products' => $h->products->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ];
    }
}
