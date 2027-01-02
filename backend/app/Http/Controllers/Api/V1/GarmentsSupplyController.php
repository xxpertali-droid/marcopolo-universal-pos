<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentCommissionRecord;
use App\Models\GarmentCommissionRule;
use App\Models\GarmentConsignmentStock;
use App\Models\GarmentFabricMovement;
use App\Models\GarmentFabricStock;
use App\Models\GarmentProductionOrder;
use App\Models\GarmentPurchasePlan;
use App\Models\GarmentStoreTransfer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Garments supply chain: fabric inventory, garment production, purchase
 * planning, inter-branch store transfers, sales commissions and consignment
 * stock.
 */
class GarmentsSupplyController extends Controller
{
    use GuardsBusinessType;

    // ---- Fabric inventory ----------------------------------------------------

    public function fabricStocks(Request $request)
    {
        $query = GarmentFabricStock::with('fabric:id,name,unit,cost_per_unit')
            ->where(Setting::activeBusinessScope());
        if ($request->filled('fabric_id')) {
            $query->where('fabric_id', $request->input('fabric_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json(['success' => true, 'message' => 'Fabric stock retrieved', 'data' => $query->latest()->get()]);
    }

    public function storeFabricStock(Request $request)
    {
        $data = $request->validate([
            'fabric_id' => 'required|integer|exists:garment_fabrics,id',
            'roll_number' => 'nullable|string|max:60',
            'quantity' => 'required|numeric|gt:0',
            'unit' => 'nullable|string|max:20',
            'cost_per_unit' => 'nullable|numeric|min:0',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
        ]);

        $stock = DB::transaction(function () use ($data, $request) {
            $stock = GarmentFabricStock::create(array_merge($data, [
                'business_type' => Setting::activeBusinessType(),
                'status' => 'in_stock',
                'created_by' => $request->user()->id,
            ]));
            GarmentFabricMovement::create([
                'business_type' => Setting::activeBusinessType(),
                'fabric_stock_id' => $stock->id,
                'type' => 'purchase',
                'quantity' => $data['quantity'],
                'reference' => $stock->roll_number,
                'notes' => 'Initial fabric purchase',
                'created_by' => $request->user()->id,
            ]);

            return $stock;
        });

        return response()->json(['success' => true, 'message' => 'Fabric stock added', 'data' => $stock->load('fabric')], 201);
    }

    public function fabricMovement(Request $request, GarmentFabricStock $fabricStock)
    {
        $this->assertInActiveBusiness($fabricStock);
        $data = $request->validate([
            'type' => ['required', Rule::in(GarmentFabricMovement::TYPES)],
            'quantity' => 'required|numeric|gt:0',
            'reference' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:255',
        ]);

        $qty = (float) $data['quantity'];
        $movement = DB::transaction(function () use ($data, $fabricStock, $qty, $request) {
            $current = (float) $fabricStock->quantity;
            if ($data['type'] === 'issue') {
                if ($qty > $current) {
                    throw ValidationException::withMessages(['quantity' => "Only {$current} unit(s) of this fabric are in stock."]);
                }
                $fabricStock->quantity = round($current - $qty, 3);
            } elseif ($data['type'] === 'adjustment') {
                $fabricStock->quantity = round($current + $qty, 3);
            } else { // purchase / return
                $fabricStock->quantity = round($current + $qty, 3);
            }
            if ((float) $fabricStock->quantity <= 0) {
                $fabricStock->status = 'consumed';
            } elseif ($fabricStock->status === 'consumed') {
                $fabricStock->status = 'in_stock';
            }
            $fabricStock->save();

            return GarmentFabricMovement::create([
                'business_type' => Setting::activeBusinessType(),
                'fabric_stock_id' => $fabricStock->id,
                'type' => $data['type'],
                'quantity' => $qty,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Fabric movement recorded',
            'data' => ['stock' => $fabricStock->fresh(), 'movement' => $movement],
        ], 201);
    }

    // ---- Garment production --------------------------------------------------

    public function productionOrders()
    {
        $rows = GarmentProductionOrder::with('product:id,name', 'items')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get();

        return response()->json(['success' => true, 'message' => 'Production orders retrieved', 'data' => $rows]);
    }

    public function storeProductionOrder(Request $request)
    {
        $data = $this->validateProductionOrder($request);
        $items = $data['items'] ?? [];
        unset($data['items']);

        $order = DB::transaction(function () use ($data, $items, $request) {
            $order = GarmentProductionOrder::create(array_merge($data, [
                'business_type' => Setting::activeBusinessType(),
                'order_number' => $this->nextNumber('PROD', GarmentProductionOrder::class, 'order_number'),
                'status' => 'planned',
                'created_by' => $request->user()->id,
            ]));
            $this->syncProductionItems($order, $items);

            return $order;
        });

        return response()->json(['success' => true, 'message' => 'Production order created', 'data' => $order->load('items')], 201);
    }

    public function updateProductionOrder(Request $request, GarmentProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        if ($productionOrder->status === 'completed') {
            throw ValidationException::withMessages(['status' => 'A completed production order cannot be edited.']);
        }
        $data = $this->validateProductionOrder($request, true);
        if (array_key_exists('items', $data)) {
            $this->syncProductionItems($productionOrder, $data['items'] ?? []);
            unset($data['items']);
        }
        $productionOrder->update($data);

        return response()->json(['success' => true, 'message' => 'Production order updated', 'data' => $productionOrder->fresh('items')]);
    }

    public function productionStatus(Request $request, GarmentProductionOrder $productionOrder)
    {
        $this->assertInActiveBusiness($productionOrder);
        $data = $request->validate(['status' => ['required', Rule::in(GarmentProductionOrder::STATUSES)]]);

        DB::transaction(function () use ($productionOrder, $data, $request) {
            $productionOrder->update(['status' => $data['status']]);

            // Completing a production order receives the finished garments into
            // stock (once): each item's quantity is added to its variant (or the
            // product's aggregate) so they become sellable.
            if ($data['status'] === 'completed' && $productionOrder->quantity_completed === 0) {
                $this->receiveProduction($productionOrder, $request->user()->id, $request->user()->branch_id);
            }
        });

        return response()->json(['success' => true, 'message' => 'Production status updated', 'data' => $productionOrder->fresh('items')]);
    }

    // ---- Purchase planning ---------------------------------------------------

    public function purchasePlans()
    {
        $rows = GarmentPurchasePlan::with('items', 'items.product:id,name', 'supplier:id,name')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get();

        return response()->json(['success' => true, 'message' => 'Purchase plans retrieved', 'data' => $rows]);
    }

    public function storePurchasePlan(Request $request)
    {
        $data = $this->validatePurchasePlan($request);
        $items = $data['items'] ?? [];
        unset($data['items']);

        $plan = DB::transaction(function () use ($data, $items, $request) {
            $plan = GarmentPurchasePlan::create(array_merge($data, [
                'business_type' => Setting::activeBusinessType(),
                'plan_number' => $this->nextNumber('PP', GarmentPurchasePlan::class, 'plan_number'),
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]));
            $this->syncPlanItems($plan, $items);

            return $plan;
        });

        return response()->json(['success' => true, 'message' => 'Purchase plan created', 'data' => $plan->load('items')], 201);
    }

    public function updatePurchasePlan(Request $request, GarmentPurchasePlan $purchasePlan)
    {
        $this->assertInActiveBusiness($purchasePlan);
        if (in_array($purchasePlan->status, ['received', 'cancelled'], true)) {
            throw ValidationException::withMessages(['status' => 'A closed purchase plan cannot be edited.']);
        }
        $data = $this->validatePurchasePlan($request, true);
        if (array_key_exists('items', $data)) {
            $this->syncPlanItems($purchasePlan, $data['items'] ?? []);
            unset($data['items']);
        }
        $purchasePlan->update($data);

        return response()->json(['success' => true, 'message' => 'Purchase plan updated', 'data' => $purchasePlan->fresh('items')]);
    }

    public function purchasePlanStatus(Request $request, GarmentPurchasePlan $purchasePlan)
    {
        $this->assertInActiveBusiness($purchasePlan);
        $data = $request->validate(['status' => ['required', Rule::in(['draft', 'approved', 'ordered', 'received', 'cancelled'])]]);

        DB::transaction(function () use ($purchasePlan, $data, $request) {
            $purchasePlan->update(['status' => $data['status']]);

            // Receiving a plan adds every line's quantity to stock once.
            if ($data['status'] === 'received') {
                $purchasePlan->loadMissing('items.product', 'items.variant');
                foreach ($purchasePlan->items as $item) {
                    if ((int) $item->received_qty >= (int) $item->quantity) {
                        continue;
                    }
                    $qty = (int) $item->quantity - (int) $item->received_qty;
                    $this->addStock($item->product_id, $item->variant_id, $qty, 'purchase', 'Purchase plan '.$purchasePlan->plan_number, $request->user()->id, $request->user()->branch_id);
                    $item->update(['received_qty' => $item->quantity]);
                }
            }
        });

        return response()->json(['success' => true, 'message' => 'Purchase plan status updated', 'data' => $purchasePlan->fresh('items')]);
    }

    // ---- Store transfers -----------------------------------------------------

    public function transfers()
    {
        $rows = GarmentStoreTransfer::with('fromBranch:id,name', 'toBranch:id,name', 'items.product:id,name', 'items.variant:id,name,size,color')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get();

        return response()->json(['success' => true, 'message' => 'Store transfers retrieved', 'data' => $rows]);
    }

    public function storeTransfer(Request $request)
    {
        $data = $request->validate([
            'from_branch_id' => 'nullable|integer|exists:branches,id',
            'to_branch_id' => 'required|integer|exists:branches,id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        if (! empty($data['from_branch_id']) && (int) $data['from_branch_id'] === (int) $data['to_branch_id']) {
            throw ValidationException::withMessages(['to_branch_id' => 'The source and destination branch must differ.']);
        }

        $transfer = DB::transaction(function () use ($data, $request) {
            $transfer = GarmentStoreTransfer::create([
                'business_type' => Setting::activeBusinessType(),
                'transfer_number' => $this->nextNumber('TRF', GarmentStoreTransfer::class, 'transfer_number'),
                'from_branch_id' => $data['from_branch_id'] ?? null,
                'to_branch_id' => $data['to_branch_id'],
                'status' => 'in_transit',
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['items'] as $line) {
                $product = Product::findOrFail($line['product_id']);
                $this->assertProductInActiveBusiness($product);

                // Hold the goods out of sellable stock while they are in transit.
                $this->addStock($line['product_id'], $line['variant_id'] ?? null, -(int) $line['quantity'], 'transfer_out', 'Transfer '.$transfer->transfer_number, $request->user()->id, $request->user()->branch_id);

                $transfer->items()->create([
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'] ?? null,
                    'quantity' => (int) $line['quantity'],
                    'received_qty' => 0,
                ]);
            }

            return $transfer;
        });

        return response()->json(['success' => true, 'message' => 'Transfer created', 'data' => $transfer->load('items')], 201);
    }

    public function receiveTransfer(Request $request, GarmentStoreTransfer $transfer)
    {
        $this->assertInActiveBusiness($transfer);
        if ($transfer->status !== 'in_transit') {
            throw ValidationException::withMessages(['status' => 'Only an in-transit transfer can be received.']);
        }

        DB::transaction(function () use ($transfer, $request) {
            $transfer->loadMissing('items');
            foreach ($transfer->items as $item) {
                $this->addStock($item->product_id, $item->variant_id, (int) $item->quantity, 'transfer_in', 'Transfer received '.$transfer->transfer_number, $request->user()->id, $transfer->to_branch_id);
                $item->update(['received_qty' => $item->quantity]);
            }
            $transfer->update(['status' => 'received']);
        });

        return response()->json(['success' => true, 'message' => 'Transfer received', 'data' => $transfer->fresh('items')]);
    }

    public function cancelTransfer(Request $request, GarmentStoreTransfer $transfer)
    {
        $this->assertInActiveBusiness($transfer);
        if ($transfer->status !== 'in_transit') {
            throw ValidationException::withMessages(['status' => 'Only an in-transit transfer can be cancelled.']);
        }

        DB::transaction(function () use ($transfer, $request) {
            $transfer->loadMissing('items');
            foreach ($transfer->items as $item) {
                // Restore the held goods back to the source.
                $this->addStock($item->product_id, $item->variant_id, (int) $item->quantity, 'transfer_cancel', 'Transfer cancelled '.$transfer->transfer_number, $request->user()->id, $transfer->from_branch_id);
            }
            $transfer->update(['status' => 'cancelled']);
        });

        return response()->json(['success' => true, 'message' => 'Transfer cancelled', 'data' => $transfer->fresh('items')]);
    }

    // ---- Commission management -----------------------------------------------

    public function commissionRules()
    {
        $rows = GarmentCommissionRule::where(Setting::activeBusinessScope())->latest()->get();

        return response()->json(['success' => true, 'message' => 'Commission rules retrieved', 'data' => $rows]);
    }

    public function storeCommissionRule(Request $request)
    {
        $data = $request->validate([
            'staff_id' => 'nullable|integer|exists:users,id',
            'category_id' => 'nullable|integer|exists:categories,id',
            'rate_percent' => 'nullable|numeric|min:0|max:100',
            'flat_amount' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();
        $rule = GarmentCommissionRule::create($data);

        return response()->json(['success' => true, 'message' => 'Commission rule created', 'data' => $rule], 201);
    }

    public function updateCommissionRule(Request $request, GarmentCommissionRule $commissionRule)
    {
        $this->assertInActiveBusiness($commissionRule);
        $data = $request->validate([
            'staff_id' => 'nullable|integer|exists:users,id',
            'category_id' => 'nullable|integer|exists:categories,id',
            'rate_percent' => 'nullable|numeric|min:0|max:100',
            'flat_amount' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
        ]);
        $commissionRule->update($data);

        return response()->json(['success' => true, 'message' => 'Commission rule updated', 'data' => $commissionRule->fresh()]);
    }

    public function destroyCommissionRule(GarmentCommissionRule $commissionRule)
    {
        $this->assertInActiveBusiness($commissionRule);
        $commissionRule->delete();

        return response()->json(['success' => true, 'message' => 'Commission rule removed']);
    }

    public function commissionRecords(Request $request)
    {
        $query = GarmentCommissionRecord::with('staff:id,name', 'product:id,name')
            ->where(Setting::activeBusinessScope());
        if ($request->filled('staff_id')) {
            $query->where('staff_id', $request->input('staff_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('period')) {
            $query->where('period', $request->input('period'));
        }

        $rows = $query->latest()->limit(500)->get();

        return response()->json([
            'success' => true,
            'message' => 'Commission records retrieved',
            'data' => [
                'items' => $rows,
                'totals' => [
                    'count' => $rows->count(),
                    'sale_amount' => round($rows->sum('sale_amount'), 2),
                    'commission_amount' => round($rows->sum('commission_amount'), 2),
                    'pending' => round($rows->where('status', 'pending')->sum('commission_amount'), 2),
                    'paid' => round($rows->where('status', 'paid')->sum('commission_amount'), 2),
                ],
            ],
        ]);
    }

    public function payCommissionRecord(GarmentCommissionRecord $commissionRecord)
    {
        $this->assertInActiveBusiness($commissionRecord);
        $commissionRecord->update(['status' => 'paid']);

        return response()->json(['success' => true, 'message' => 'Commission marked paid', 'data' => $commissionRecord->fresh()]);
    }

    // ---- Consignment stock ---------------------------------------------------

    public function consignmentStocks()
    {
        $rows = GarmentConsignmentStock::with('product:id,name', 'variant:id,name,size,color', 'supplier:id,name')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get()
            ->map(fn ($c) => array_merge($c->toArray(), ['available_quantity' => $c->availableQuantity()]));

        return response()->json(['success' => true, 'message' => 'Consignment stock retrieved', 'data' => $rows]);
    }

    public function storeConsignmentStock(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'consignor_name' => 'nullable|string|max:150',
            'product_id' => 'required|integer|exists:products,id',
            'variant_id' => 'nullable|integer|exists:product_variants,id',
            'quantity_received' => 'required|integer|min:1',
            'unit_cost' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
        ]);
        $this->assertProductIdInActiveBusiness((int) $data['product_id']);

        $consignment = DB::transaction(function () use ($data, $request) {
            $consignment = GarmentConsignmentStock::create(array_merge($data, [
                'business_type' => Setting::activeBusinessType(),
                'status' => 'active',
                'received_at' => now(),
            ]));
            $this->addStock($data['product_id'], $data['variant_id'] ?? null, (int) $data['quantity_received'], 'consignment_in', 'Consignment stock received', $request->user()->id, $request->user()->branch_id);

            return $consignment;
        });

        return response()->json(['success' => true, 'message' => 'Consignment stock recorded', 'data' => $consignment], 201);
    }

    public function sellConsignmentStock(Request $request, GarmentConsignmentStock $consignmentStock)
    {
        $this->assertInActiveBusiness($consignmentStock);
        $data = $request->validate(['quantity' => 'required|integer|min:1']);

        DB::transaction(function () use ($consignmentStock, $data, $request) {
            $available = $consignmentStock->availableQuantity();
            if ((int) $data['quantity'] > $available) {
                throw ValidationException::withMessages(['quantity' => "Only {$available} unit(s) of consignment stock are available."]);
            }
            $this->addStock($consignmentStock->product_id, $consignmentStock->variant_id, -(int) $data['quantity'], 'consignment_sale', 'Consignment stock sold', $request->user()->id, $request->user()->branch_id);
            $consignmentStock->increment('quantity_sold', (int) $data['quantity']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Consignment sale recorded',
            'data' => $consignmentStock->fresh(),
        ]);
    }

    public function returnConsignmentStock(Request $request, GarmentConsignmentStock $consignmentStock)
    {
        $this->assertInActiveBusiness($consignmentStock);
        $data = $request->validate(['quantity' => 'required|integer|min:1']);

        DB::transaction(function () use ($consignmentStock, $data, $request) {
            $available = $consignmentStock->availableQuantity();
            if ((int) $data['quantity'] > $available) {
                throw ValidationException::withMessages(['quantity' => "Only {$available} unit(s) of consignment stock are available."]);
            }
            $this->addStock($consignmentStock->product_id, $consignmentStock->variant_id, -(int) $data['quantity'], 'consignment_return', 'Consignment stock returned', $request->user()->id, $request->user()->branch_id);
            $consignmentStock->increment('quantity_returned', (int) $data['quantity']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Consignment return recorded',
            'data' => $consignmentStock->fresh(),
        ]);
    }

    // ---- Helpers -------------------------------------------------------------

    private function validateProductionOrder(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'product_id' => "{$req}|integer|exists:products,id",
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'fabric_id' => 'nullable|integer|exists:garment_fabrics,id',
            'style_id' => 'nullable|integer|exists:garment_styles,id',
            'quantity_planned' => 'nullable|integer|min:0',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.size' => 'nullable|string|max:40',
            'items.*.color' => 'nullable|string|max:60',
            'items.*.quantity' => 'required_with:items|integer|min:0',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }
        foreach ($data['items'] ?? [] as $item) {
            if (! empty($item['variant_id'])) {
                $this->assertProductVariantInActiveBusiness((int) $item['variant_id']);
            }
        }

        return $data;
    }

    private function syncProductionItems(GarmentProductionOrder $order, array $items): void
    {
        $order->items()->delete();
        foreach ($items as $item) {
            $order->items()->create([
                'variant_id' => $item['variant_id'] ?? null,
                'size' => $item['size'] ?? null,
                'color' => $item['color'] ?? null,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'stage' => 'planned',
            ]);
        }
        if ($order->items()->count() > 0) {
            $order->update(['quantity_planned' => (int) $order->items()->sum('quantity')]);
        }
    }

    private function receiveProduction(GarmentProductionOrder $order, int $userId, ?int $branchId): void
    {
        $order->loadMissing('items');
        $completed = 0;
        foreach ($order->items as $item) {
            $qty = (int) $item->quantity;
            if ($qty <= 0) {
                continue;
            }
            $this->addStock($order->product_id, $item->variant_id, $qty, 'production', 'Production '.$order->order_number, $userId, $branchId);
            $item->update(['stage' => 'completed']);
            $completed += $qty;
        }
        if ($order->items->isEmpty() && (int) $order->quantity_planned > 0) {
            $this->addStock($order->product_id, null, (int) $order->quantity_planned, 'production', 'Production '.$order->order_number, $userId, $branchId);
            $completed = (int) $order->quantity_planned;
        }
        $order->update(['quantity_completed' => $completed]);
    }

    private function validatePurchasePlan(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'season' => 'nullable|string|max:40',
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.fabric_id' => 'nullable|integer|exists:garment_fabrics,id',
            'items.*.quantity' => 'required_with:items|integer|min:0',
            'items.*.expected_cost' => 'nullable|numeric|min:0',
        ]);

        $this->assertSupplierIdInActiveBusiness(isset($data['supplier_id']) ? (int) $data['supplier_id'] : null);
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);
        foreach ($data['items'] ?? [] as $item) {
            if (! empty($item['variant_id'])) {
                $this->assertProductVariantInActiveBusiness((int) $item['variant_id']);
            }
        }

        return $data;
    }

    private function syncPlanItems(GarmentPurchasePlan $plan, array $items): void
    {
        $plan->items()->delete();
        $total = 0;
        foreach ($items as $item) {
            $qty = (int) ($item['quantity'] ?? 0);
            $cost = (float) ($item['expected_cost'] ?? 0);
            $plan->items()->create([
                'product_id' => $item['product_id'] ?? null,
                'variant_id' => $item['variant_id'] ?? null,
                'fabric_id' => $item['fabric_id'] ?? null,
                'quantity' => $qty,
                'expected_cost' => $cost,
                'received_qty' => 0,
            ]);
            $total += $qty * $cost;
        }
        $plan->update(['total_cost' => round($total, 2)]);
    }

    /**
     * Move stock for a product/variant and mirror it onto the product aggregate.
     * A variant line always adjusts both the variant's own stock and the product
     * total so the aggregate never drifts from the matrix.
     */
    private function addStock(int $productId, ?int $variantId, int $qty, string $type, string $reason, ?int $userId, ?int $branchId): void
    {
        // stock_adjustments.type is a fixed enum; map the supply-flow labels to
        // its allowed values so the stock ledger never rejects a movement.
        $type = match ($type) {
            'transfer_out', 'transfer_in', 'transfer_cancel' => 'transfer',
            'consignment_in' => 'restock',
            'consignment_sale' => 'sale',
            'consignment_return' => 'adjustment',
            default => $type,
        };

        $product = Product::findOrFail($productId);
        if ($variantId) {
            $variant = ProductVariant::where('product_id', $productId)->findOrFail($variantId);
            $newQty = (int) $variant->stock_quantity + $qty;
            if ($newQty < 0) {
                throw ValidationException::withMessages(['stock' => "Insufficient stock for variant \"{$variant->name}\" (only {$variant->stock_quantity} left)."]);
            }
            $variant->stock_quantity = $newQty;
            $variant->save();
        }
        $product->adjustStock($qty, $type, $reason, $userId, $branchId);
    }

    private function nextNumber(string $prefix, string $model, string $column): string
    {
        $base = $prefix.'-'.now()->format('ymd');
        $n = 0;
        while ($model::where($column, $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }
}
