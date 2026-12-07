<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;

class BranchController extends Controller
{
    public function index()
    {
        $branches = Branch::withCount('users', 'orders')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Branches retrieved',
            'data' => $branches,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:20|unique:branches,code',
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_active' => 'nullable|boolean',
        ]);

        $branch = Branch::create([
            'name' => $data['name'],
            'code' => $data['code'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Branch created',
            'data' => $branch->fresh()->loadCount('users', 'orders'),
        ], 201);
    }

    public function update(Request $request, Branch $branch)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:150',
            'code' => 'sometimes|string|max:20|unique:branches,code,'.$branch->id,
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_active' => 'sometimes|boolean',
        ]);

        $branch->update(array_filter([
            'name' => $data['name'] ?? null,
            'code' => $data['code'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'is_active' => $data['is_active'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json([
            'success' => true,
            'message' => 'Branch updated',
            'data' => $branch->fresh()->loadCount('users', 'orders'),
        ]);
    }

    public function destroy(Branch $branch)
    {
        if ($branch->users()->exists() || $branch->orders()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a branch that has users or orders. Deactivate it instead.',
            ], 422);
        }

        $branch->delete();

        return response()->json(['success' => true, 'message' => 'Branch deleted']);
    }

    /**
     * Branch-wise sales summary (orders, revenue, by payment method).
     */
    public function report()
    {
        $branches = Branch::withCount('orders')->orderBy('name')->get()->map(function (Branch $b) {
            $orders = PosOrder::where('branch_id', $b->id);
            $cash = (clone $orders)->where('payment_method', 'cash')->sum('total');
            $card = (clone $orders)->where('payment_method', 'card')->sum('total');
            $mobile = (clone $orders)->where('payment_method', 'mobile')->sum('total');

            $stock = BranchStock::where('branch_id', $b->id)->sum('quantity');

            return [
                'id' => $b->id,
                'name' => $b->name,
                'code' => $b->code,
                'orders_count' => $b->orders_count,
                'revenue' => round((float) (clone $orders)->sum('total'), 2),
                'cash' => round((float) $cash, 2),
                'card' => round((float) $card, 2),
                'mobile' => round((float) $mobile, 2),
                'users_count' => $b->users()->count(),
                'stock_units' => (int) $stock,
            ];
        });

        $all = PosOrder::all();
        $totalRevenue = round((float) $all->sum('total'), 2);

        return response()->json([
            'success' => true,
            'message' => 'Branch report',
            'data' => [
                'branches' => $branches,
                'total_revenue' => $totalRevenue,
                'total_orders' => $all->count(),
            ],
        ]);
    }

    /**
     * Inventory allocated to a branch (with warehouse/global availability).
     */
    public function stock(Request $request, Branch $branch)
    {
        $per = min(max((int) $request->input('per_page', 25), 1), 100);
        $q = $request->string('q')->trim()->toString();

        $paginator = Product::with(['category:id,name'])
            ->where('is_active', true)
            // Strict business-type isolation: a branch can only hold the ACTIVE
            // business's products. Another business's inventory never surfaces here.
            // Untagged (legacy) products are treated as belonging (safe migration).
            ->where(Setting::activeBusinessScope())
            ->when($q !== '', function ($query) use ($q) {
                $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('sku', 'like', "%{$q}%"));
            })
            ->orderBy('name')
            ->paginate($per)
            ->withQueryString();

        $allocations = BranchStock::where('branch_id', $branch->id)
            ->whereIn('product_id', $paginator->pluck('id'))
            ->pluck('quantity', 'product_id');

        $totalAllocated = BranchStock::whereIn('product_id', $paginator->pluck('id'))
            ->selectRaw('product_id, SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id');

        $items = collect($paginator->items())->map(function (Product $p) use ($allocations, $totalAllocated) {
            $allocated = (int) ($allocations[$p->id] ?? 0);
            $warehouse = max(0, (int) $p->stock_quantity - (int) ($totalAllocated[$p->id] ?? 0));
            $managed = $allocations->has($p->id);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'category' => $p->category?->name,
                'selling_price' => $p->selling_price,
                'warehouse_stock' => $warehouse,
                'global_stock' => (int) $p->stock_quantity,
                'branch_stock' => $allocated,
                'managed' => $managed,
                'is_low' => $managed && $allocated <= $p->low_stock_threshold,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Branch stock retrieved',
            'data' => [
                'items' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }
}
