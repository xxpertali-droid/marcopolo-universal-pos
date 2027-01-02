<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class BranchController extends Controller
{
    use HandlesBulkActions;
    public function index(Request $request)
    {
        // A branch-restricted admin sees only their own branch; all-branches
        // users (super owner / unassigned admins) see every branch.
        $branches = Branch::withCount('users', 'orders')
            ->when($request->user()?->scopedBranchId(), fn ($q, $id) => $q->where('id', $id))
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
        abort_if(
            $request->user()?->scopedBranchId() !== null,
            403,
            'Only an all-branches administrator can create branches.'
        );

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:20|unique:branches,code',
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_warehouse' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $branch = Branch::create([
            'name' => $data['name'],
            'code' => $data['code'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'is_warehouse' => $data['is_warehouse'] ?? false,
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
        abort_unless(
            $request->user()?->canAccessBranch($branch->id),
            403,
            'You can only manage your own branch.'
        );

        $data = $request->validate([
            'name' => 'sometimes|string|max:150',
            'code' => 'sometimes|string|max:20|unique:branches,code,'.$branch->id,
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_warehouse' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $branch->update(array_filter([
            'name' => $data['name'] ?? null,
            'code' => $data['code'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'is_warehouse' => $data['is_warehouse'] ?? null,
            'is_active' => $data['is_active'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json([
            'success' => true,
            'message' => 'Branch updated',
            'data' => $branch->fresh()->loadCount('users', 'orders'),
        ]);
    }

    public function destroy(Request $request, Branch $branch)
    {
        abort_if(
            $request->user()?->scopedBranchId() !== null,
            403,
            'Only an all-branches administrator can delete branches.'
        );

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
     * Bulk branch actions (admin only). Branches are platform-level (no business
     * type), so the scope guard still applies but every branch is in scope.
     * Supported actions: delete (only branches with no users/orders), activate,
     * deactivate.
     */
    public function bulk(Request $request)
    {
        abort_if(
            $request->user()?->scopedBranchId() !== null,
            403,
            'Only an all-branches administrator can run bulk branch actions.'
        );

        return $this->bulkAction($request, Branch::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->users()->exists() || $row->orders()->exists()) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'activate' => fn (Collection $rows) => $rows->each->update(['is_active' => true])->count(),
            'deactivate' => fn (Collection $rows) => $rows->each->update(['is_active' => false])->count(),
        ], 'branches', null); // branches is platform-level: no business_type column
    }

    /**
     * Branch-wise sales summary (orders, revenue, by payment method).
     */
    public function report(Request $request)
    {
        $branches = Branch::withCount(['orders' => fn ($q) => $q->where(Setting::activeBusinessScope())])
            ->when($request->user()?->scopedBranchId(), fn ($q, $id) => $q->where('id', $id))
            ->orderBy('name')
            ->get()
            ->map(function (Branch $b) {
                // Strict business-type isolation: a branch report aggregates only
                // the ACTIVE business's orders, never another vertical's revenue.
                $orders = PosOrder::where('branch_id', $b->id)->where(Setting::activeBusinessScope());
                $cash = (clone $orders)->where('payment_method', 'cash')->sum('total');
                $card = (clone $orders)->where('payment_method', 'card')->sum('total');
                $mobile = (clone $orders)->where('payment_method', 'mobile')->sum('total');

                // Branch stock is only meaningful for products the active business owns.
                $stock = BranchStock::where('branch_id', $b->id)
                    ->whereIn('product_id', Product::select('id')->where(Setting::activeBusinessScope()))
                    ->sum('quantity');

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

        // Totals are ALSO scoped to the active business (never another vertical).
        $all = PosOrder::where(Setting::activeBusinessScope());
        $totalRevenue = round((float) (clone $all)->sum('total'), 2);

        return response()->json([
            'success' => true,
            'message' => 'Branch report',
            'data' => [
                'branches' => $branches,
                'total_revenue' => $totalRevenue,
                'total_orders' => (clone $all)->count(),
            ],
        ]);
    }

    /**
     * Inventory allocated to a branch (with warehouse/global availability).
     */
    public function stock(Request $request, Branch $branch)
    {
        abort_unless(
            $request->user()?->canAccessBranch($branch->id),
            403,
            'You can only view your own branch stock.'
        );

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
