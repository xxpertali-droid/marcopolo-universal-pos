<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RestaurantTable;
use Illuminate\Http\Request;

class RestaurantTableController extends Controller
{
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = RestaurantTable::query();
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $paginator = $query->latest()->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Tables retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($t) => $this->present($t)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(RestaurantTable $restaurantTable)
    {
        return response()->json([
            'success' => true,
            'message' => 'Table retrieved successfully',
            'data' => $this->present($restaurantTable),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:50|unique:restaurant_tables,code',
            'capacity' => 'nullable|integer|min:1',
            'status' => 'nullable|in:available,occupied,reserved,cleaning',
            'floor' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        // A unique code is required by the schema but the table form only
        // captures the name — derive a unique code from it (name is the natural
        // identifier on the floor grid; append a suffix if the name repeats).
        if (empty($data['code'])) {
            $data['code'] = $this->deriveUniqueCode($data['name']);
        }

        $table = RestaurantTable::create($data);
        $table->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Table created successfully',
            'data' => $this->present($table),
        ], 201);
    }

    public function update(Request $request, RestaurantTable $restaurantTable)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:50|unique:restaurant_tables,code,'.$restaurantTable->id,
            'capacity' => 'nullable|integer|min:1',
            'status' => 'nullable|in:available,occupied,reserved,cleaning',
            'floor' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        // Keep the existing code unless an explicit new one is provided (the
        // form only edits name/capacity/status). Derive one only when the row
        // has no code yet (legacy row).
        if (array_key_exists('code', $data) && $data['code'] !== null && $data['code'] !== '') {
            $data['code'] = $data['code'];
        } elseif ($restaurantTable->code) {
            $data['code'] = $restaurantTable->code;
        } else {
            $data['code'] = $this->deriveUniqueCode($data['name'], $restaurantTable->id);
        }

        $restaurantTable->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Table updated successfully',
            'data' => $this->present($restaurantTable->fresh()),
        ]);
    }

    /**
     * Build a unique code from a table name (the floor-grid identifier). If the
     * name collides with an existing code, append a numeric suffix.
     */
    private function deriveUniqueCode(string $name, ?int $ignoreId = null): string
    {
        $base = substr(trim($name), 0, 50) ?: 'T';
        $code = $base;
        $i = 1;
        while (RestaurantTable::where('code', $code)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $code = substr($base, 0, 46).'-'.($i++);
        }

        return $code;
    }

    public function status(Request $request, RestaurantTable $restaurantTable)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', RestaurantTable::STATUSES),
        ]);

        $restaurantTable->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Table status updated',
            'data' => $this->present($restaurantTable->fresh()),
        ]);
    }

    public function destroy(RestaurantTable $restaurantTable)
    {
        $restaurantTable->delete();

        return response()->json([
            'success' => true,
            'message' => 'Table deleted successfully',
        ]);
    }

    private function present(RestaurantTable $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'capacity' => $t->capacity,
            'status' => $t->status,
            'floor' => $t->floor,
            'is_active' => (bool) $t->is_active,
            'created_at' => $t->created_at,
            'updated_at' => $t->updated_at,
        ];
    }
}
