<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Customer;
use App\Models\CustomerLoyaltyEntry;
use App\Models\CustomerGroup;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Retail Store vertical module (gated by the `retail_store` module flag):
 * promotions (seasonal sales), loyalty/membership rules and retail reports
 * (top sellers, variant stock, loyalty ledger, promotion performance).
 *
 * Everything is scoped to the ACTIVE business type so a retail install never
 * touches another vertical's catalog.
 */
class RetailController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    /** Loyalty rule setting keys (configurable earn/redeem). */
    public const LOYALTY_RULE_KEYS = [
        'loyalty_earn_rate',      // points earned per currency unit spent
        'loyalty_redeem_rate',    // currency discount per point redeemed
        'loyalty_min_redeem',     // minimum points required to redeem
    ];

    public const LOYALTY_RULE_DEFAULTS = [
        'loyalty_earn_rate' => '1',
        'loyalty_redeem_rate' => '1',
        'loyalty_min_redeem' => '0',
    ];

    // ---- Promotions (seasonal sales) ---------------------------------------

    public function promotions(Request $request)
    {
        $rows = Promotion::where('business_type', Setting::activeBusinessType())
            ->orderBy('start_date', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Promotions retrieved',
            'data' => $rows,
        ]);
    }

    public function storePromotion(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'type' => ['required', Rule::in(['category', 'product'])],
            'target_id' => 'required|integer',
            'kind' => ['sometimes', Rule::in(Promotion::KINDS)],
            'discount_type' => ['required', Rule::in(['percent', 'fixed'])],
            'discount_value' => 'required|numeric|min:0',
            'buy_qty' => 'nullable|integer|min:1|max:1000',
            'get_qty' => 'nullable|integer|min:0|max:1000',
            'min_quantity' => 'nullable|integer|min:1|max:1000',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'is_active' => 'sometimes|boolean',
        ]);

        $data['business_type'] = Setting::activeBusinessType();
        $data['kind'] = $data['kind'] ?? 'standard';
        $promo = Promotion::create($data);

        app(AuditService::class)->log('retail.promotion.created', $request->user()->id, ['name' => $promo->name], 'Promotion created', Promotion::class, $promo->id);

        return response()->json(['success' => true, 'message' => 'Promotion created', 'data' => $promo], 201);
    }

    public function updatePromotion(Request $request, Promotion $promotion)
    {
        $this->assertOwnsPromotion($promotion);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'type' => ['sometimes', Rule::in(['category', 'product'])],
            'target_id' => 'sometimes|integer',
            'kind' => ['sometimes', Rule::in(Promotion::KINDS)],
            'discount_type' => ['sometimes', Rule::in(['percent', 'fixed'])],
            'discount_value' => 'sometimes|numeric|min:0',
            'buy_qty' => 'nullable|integer|min:1|max:1000',
            'get_qty' => 'nullable|integer|min:0|max:1000',
            'min_quantity' => 'nullable|integer|min:1|max:1000',
            'start_date' => 'sometimes|date',
            'end_date' => 'sometimes|date|after_or_equal:start_date',
            'is_active' => 'sometimes|boolean',
        ]);
        $promotion->update($data);

        return response()->json(['success' => true, 'message' => 'Promotion updated', 'data' => $promotion->fresh()]);
    }

    public function destroyPromotion(Request $request, Promotion $promotion)
    {
        $this->assertOwnsPromotion($promotion);
        $promotion->delete();

        return response()->json(['success' => true, 'message' => 'Promotion deleted']);
    }

    /**
     * Bulk promotion actions (admin, module-gated). Supported: delete, activate,
     * deactivate, edit (discount_value / end_date / is_active).
     */
    public function bulkPromotions(Request $request)
    {
        return $this->bulkAction($request, Promotion::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'discount_value' => ['type' => 'number'],
                'end_date' => ['type' => 'string'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'promotions');
    }

    // ---- Loyalty / membership rules ----------------------------------------

    public function loyaltyRules()
    {
        $rules = [];
        foreach (self::LOYALTY_RULE_KEYS as $key) {
            $rules[$key] = (float) Setting::value($key, self::LOYALTY_RULE_DEFAULTS[$key]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Loyalty rules',
            'data' => array_merge($rules, [
                'tiers' => CustomerGroup::whereNotNull('id')->orderBy('credit_limit')->get(['id', 'name']),
            ]),
        ]);
    }

    public function updateLoyaltyRules(Request $request)
    {
        $data = $request->validate([
            'loyalty_earn_rate' => 'nullable|numeric|min:0',
            'loyalty_redeem_rate' => 'nullable|numeric|min:0',
            'loyalty_min_redeem' => 'nullable|numeric|min:0',
        ]);

        foreach (self::LOYALTY_RULE_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                Setting::set($key, (string) round((float) $data[$key], 4));
            }
        }

        app(AuditService::class)->log('retail.loyalty_rules', $request->user()->id, array_keys($data), 'Loyalty rules updated');

        return response()->json(['success' => true, 'message' => 'Loyalty rules updated', 'data' => $this->loyaltyRules()->getData(true)['data']]);
    }

    // ---- Retail reports -----------------------------------------------------

    /**
     * Top selling items over a window (reuses the aggregate sold-quantity query).
     */
    public function topSelling(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365', 'limit' => 'nullable|integer|min:1|max:200']);
        $days = (int) ($data['days'] ?? 30);
        $limit = (int) ($data['limit'] ?? 20);
        $since = now()->subDays($days)->startOfDay();
        $type = Setting::activeBusinessType();

        $rows = \App\Models\PosOrderItem::query()
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_orders.status', 'paid')
            // Scope to the ACTIVE business's orders. Ordering the order itself
            // (not just the product) is what keeps other verticals' sales of
            // untagged products (business_type NULL) out of this report.
            ->where(fn ($q) => $q->where('pos_orders.business_type', $type)->orWhereNull('pos_orders.business_type'))
            ->where('pos_order_items.created_at', '>=', $since)
            ->where(fn ($q) => $q->where('products.business_type', $type)->orWhereNull('products.business_type'))
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id as product_id, products.name, products.sku')
            ->selectRaw('SUM(pos_order_items.quantity) as quantity_sold')
            ->selectRaw('SUM(pos_order_items.line_total) as revenue')
            ->orderByDesc('quantity_sold')
            ->limit($limit)
            ->get();

        return response()->json(['success' => true, 'message' => 'Top selling items', 'data' => $rows]);
    }

    /**
     * Variant-wise stock for a product (or across the catalog when no product).
     */
    public function variantStock(Request $request)
    {
        $data = $request->validate(['product_id' => 'nullable|integer|exists:products,id']);
        $type = Setting::activeBusinessType();

        $query = ProductVariant::query()
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where(fn ($q) => $q->where('products.business_type', $type)->orWhereNull('products.business_type'));

        if (! empty($data['product_id'])) {
            $query->where('product_variants.product_id', $data['product_id']);
        }

        $rows = $query->select('product_variants.id', 'product_variants.product_id', 'products.name as product_name')
            ->selectRaw('product_variants.name as variant_name')
            ->selectRaw('product_variants.sku, product_variants.barcode')
            ->selectRaw('product_variants.price, product_variants.stock_quantity')
            ->orderBy('products.name')->orderBy('product_variants.name')
            ->get();

        return response()->json(['success' => true, 'message' => 'Variant stock', 'data' => $rows]);
    }

    /**
     * Loyalty points ledger per customer (earned / redeemed) over a window.
     */
    public function loyaltyReport(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $since = now()->subDays($days)->startOfDay();

        $entries = CustomerLoyaltyEntry::where('created_at', '>=', $since)
            // Scope the ledger to the active business's customers so a retail
            // report never leaks another vertical's loyalty entries.
            ->whereHas('customer', fn ($q) => $q->where(fn ($w) => $w
                ->where('business_type', Setting::activeBusinessType())
                ->orWhereNull('business_type')))
            ->with('customer')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($e) => [
                'customer_id' => $e->customer_id,
                'customer_name' => $e->customer?->name ?? '—',
                'points' => (int) $e->points,
                'balance' => (int) $e->balance_after,
                'reference' => $e->reference,
                'created_at' => $e->created_at?->toDateTimeString(),
            ]);

        return response()->json(['success' => true, 'message' => 'Loyalty report', 'data' => ['days' => $days, 'entries' => $entries]]);
    }

    /**
     * Promotion performance: total discount applied per promotion.
     */
    public function promotionPerformance()
    {
        $type = Setting::activeBusinessType();
        $rows = PosOrder::query()
            ->where('promotion_discount', '>', 0)
            ->whereNotNull('promotion_id')
            ->join('promotions', 'promotions.id', '=', 'pos_orders.promotion_id')
            ->where('promotions.business_type', $type)
            ->groupBy('promotions.id', 'promotions.name')
            ->selectRaw('promotions.id as promotion_id, promotions.name')
            ->selectRaw('COUNT(pos_orders.id) as orders_count')
            ->selectRaw('SUM(pos_orders.promotion_discount) as total_discount')
            ->orderByDesc('total_discount')
            ->get();

        return response()->json(['success' => true, 'message' => 'Promotion performance', 'data' => $rows]);
    }

    /**
     * All in-force promotions that could apply to ANY of the given products
     * (matched by product id or category id) in a single query.
     *
     * Checkout uses this once for the whole cart and passes the result to
     * linePromotion() per line, avoiding one promotions query per line.
     *
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @return \Illuminate\Support\Collection<int, Promotion>
     */
    public static function promotionsFor(\Illuminate\Support\Collection $products): \Illuminate\Support\Collection
    {
        $productIds = $products->pluck('id')->filter()->values()->all();
        $categoryIds = $products->pluck('category_id')->filter()->unique()->values()->all();
        if (empty($productIds) && empty($categoryIds)) {
            return collect();
        }

        $types = $products
            ->map(fn (Product $p) => \App\Support\BusinessType::resolve($p->business_type))
            ->unique()
            ->values()
            ->all();

        return Promotion::query()
            ->whereIn('business_type', $types)
            ->inForce()
            ->where(function ($q) use ($productIds, $categoryIds) {
                $q->where(fn ($x) => $x->where('type', 'product')->whereIn('target_id', $productIds))
                  ->orWhere(fn ($x) => $x->where('type', 'category')->whereIn('target_id', $categoryIds));
            })
            ->get();
    }

    /**
     * Promotion auto-apply at billing: the discount (and the promotion that
     * produced it) for a single line. Returns [discount, promotion_id].
     *
     * When `$promos` (the cart-wide set from promotionsFor()) is supplied it
     * is filtered in memory instead of querying the promotions table.
     *
     * @return array{0:float,1:?int}
     */
    public static function linePromotion(Product $product, float $lineTotal, float $quantity = 1.0, ?\Illuminate\Support\Collection $promos = null): array
    {
        $businessType = \App\Support\BusinessType::resolve($product->business_type);
        if ($promos === null) {
            $promos = Promotion::query()
                ->where('business_type', $businessType)
                ->inForce()
                ->where(function ($q) use ($product) {
                    $q->where(fn ($x) => $x->where('type', 'product')->where('target_id', $product->id))
                      ->orWhere(fn ($x) => $x->where('type', 'category')->where('target_id', $product->category_id));
                })
                ->get();
        } else {
            // Pre-fetched cart-wide set: narrow to this product's business type,
            // product id and category id (same predicate as the query above).
            $promos = $promos->filter(fn (Promotion $promo) => $promo->business_type === $businessType
                && (($promo->type === 'product' && (int) $promo->target_id === (int) $product->id)
                    || ($promo->type === 'category' && $product->category_id !== null && (int) $promo->target_id === (int) $product->category_id))
            )->values();
        }

        $bestDiscount = 0.0;
        $bestId = null;

        foreach ($promos as $promo) {
            $discount = self::promotionDiscountFor($promo, $lineTotal, $quantity);
            if ($discount > $bestDiscount) {
                $bestDiscount = $discount;
                $bestId = $promo->id;
            }
        }

        return [round($bestDiscount, 2), $bestId];
    }

    /**
     * The discount a single promotion produces for a line of the given quantity.
     *   - standard: percent of the line total, or a fixed amount off
     *   - bogo:     buy `buy_qty` get `get_qty` free (proportional to the units)
     *   - quantity_tier: apply the discount only once the line reaches min_quantity
     */
    private static function promotionDiscountFor(Promotion $promo, float $lineTotal, float $quantity): float
    {
        $kind = $promo->kind ?: 'standard';

        if ($kind === 'bogo') {
            $buy = max(1, (int) ($promo->buy_qty ?? 1));
            $get = max(0, (int) ($promo->get_qty ?? 0));
            $group = $buy + $get;
            if ($get === 0 || $quantity < $group) {
                return 0.0;
            }
            $unitPrice = $quantity > 0 ? $lineTotal / $quantity : 0.0;
            // Every full group of (buy + get) units earns `get` free units.
            $freeUnits = (int) floor($quantity / $group) * $get;

            return min($freeUnits * $unitPrice, $lineTotal);
        }

        if ($kind === 'quantity_tier') {
            $minQty = (int) ($promo->min_quantity ?? 0);
            if ($minQty > 0 && $quantity < $minQty) {
                return 0.0;
            }
        }

        return $promo->discount_type === 'percent'
            ? $lineTotal * (float) $promo->discount_value / 100
            : min((float) $promo->discount_value, $lineTotal);
    }

    private function assertOwnsPromotion(Promotion $promotion): void
    {
        if ($promotion->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This promotion belongs to another business type.');
        }
    }

    // ---- Variant matrix (size × colour) -------------------------------------

    /**
     * Bulk-create variants from a size × colour matrix grid (shared logic with
     * the garments vertical via VariantMatrixService). Gated by the
     * `variant_matrix` module, which the retail vertical now enables.
     */
    public function variantMatrixStore(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $data = $request->validate(\App\Services\VariantMatrixService::rules());

        $result = app(\App\Services\VariantMatrixService::class)->create(
            $product,
            $data,
            $request->user()->id,
            $request->user()->branch_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Variant matrix created — '.$result['created'].' variant(s)',
            'data' => [
                'created' => $result['created'],
                'total_stock' => $result['total_stock'],
                'variants' => $result['variants'],
            ],
        ], 201);
    }
}
