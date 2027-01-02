<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentsExchange;
use App\Models\GiftVoucher;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\TailoringOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Garments / Clothing vertical.
 *
 *   - variant matrix (size × colour bulk create, per-variant barcode, stock)
 *   - season collections + old-stock clearance
 *   - configurable exchange policy + exchange/return records
 *   - tailoring / alteration orders
 *   - gift vouchers
 *   - size/colour, collection, exchange and dead-stock reports
 *
 * Module-gated by the garments flags (variant_matrix, season_collections,
 * exchange_policy, tailoring, gift_vouchers) so only the garments vertical can
 * reach these endpoints.
 */
class GarmentsController extends Controller
{
    use GuardsBusinessType;

    /** Known seasons/collections offered in the picker (free-form on save). */
    public const SEASONS = ['Summer', 'Winter', 'Eid', 'Wedding', 'Spring', 'Autumn', 'Casual', 'Formal'];

    // ---- Variant matrix -----------------------------------------------------

    /**
     * Bulk-create variants from a size × colour matrix grid.
     *
     * Payload:
     *   sizes: ['S','M','L'], colors: ['Red','Blue'],
     *   cells: [{size, color, stock, price, purchase_price, barcode?}]
     *
     * Every cell with a stock or price becomes a variant named "color / size".
     * Barcodes are auto-generated from the product SKU when omitted. The total
     * stock is mirrored onto the product's aggregate so the sale pool stays
     * consistent (variant sales decrement both the variant and the product).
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

    /**
     * Tag a product with a season collection + clearance flag.
     */
    public function updateProductTags(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);
        $data = $request->validate([
            'season' => 'nullable|string|max:40',
            'is_clearance' => 'nullable|boolean',
        ]);

        $product->update(array_filter([
            'season' => $data['season'] ?? null,
            'is_clearance' => $data['is_clearance'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json([
            'success' => true,
            'message' => 'Product tags updated',
            'data' => ['id' => $product->id, 'season' => $product->season, 'is_clearance' => (bool) $product->is_clearance],
        ]);
    }

    /**
     * Bulk clearance discount: apply a discount % to clearance / old-stock items.
     */
    public function clearanceBulk(Request $request)
    {
        $data = $request->validate([
            'discount_percent' => 'required|numeric|gt:0|lte:90',
            'season' => 'nullable|string|max:40',
            'apply_to' => ['nullable', Rule::in(['clearance', 'season'])],
        ]);

        $percent = (float) $data['discount_percent'];
        $query = Product::where(Setting::activeBusinessScope());

        if (($data['apply_to'] ?? 'clearance') === 'season' && ! empty($data['season'])) {
            $query->where('season', $data['season']);
        } else {
            $query->where('is_clearance', true);
        }

        $count = $query->update(['discount_percent' => $percent]);

        return response()->json([
            'success' => true,
            'message' => "Clearance discount applied to {$count} product(s)",
            'data' => ['updated' => $count, 'discount_percent' => $percent],
        ]);
    }

    // ---- Exchange policy ----------------------------------------------------

    public function exchangePolicy()
    {
        return response()->json([
            'success' => true,
            'message' => 'Exchange policy',
            'data' => ['exchange_days' => (int) Setting::value('exchange_days', 7)],
        ]);
    }

    public function updateExchangePolicy(Request $request)
    {
        $data = $request->validate(['exchange_days' => 'required|integer|min:0|max:90']);
        Setting::set('exchange_days', (int) $data['exchange_days']);

        return response()->json([
            'success' => true,
            'message' => 'Exchange policy updated',
            'data' => ['exchange_days' => (int) $data['exchange_days']],
        ]);
    }

    public function exchanges(Request $request)
    {
        $query = GarmentsExchange::with('product:id,name', 'variant:id,name,size,color', 'exchangedWith:id,name,size,color')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }
        if ($request->has('to')) {
            $query->whereDate('created_at', '<=', $request->input('to'));
        }
        if ($request->has('type')) {
            $query->where('exchange_type', $request->input('type'));
        }

        $rows = $query->latest()->limit(300)->get();

        return response()->json([
            'success' => true,
            'message' => 'Exchanges retrieved',
            'data' => [
                'items' => $rows->map(fn ($e) => $this->presentExchange($e))->values(),
                'totals' => [
                    'count' => $rows->count(),
                    'refunded' => round($rows->sum('refund_amount'), 2),
                    'collected' => round($rows->sum('collected_amount'), 2),
                ],
            ],
        ]);
    }

    public function storeExchange(Request $request)
    {
        $data = $request->validate([
            'pos_order_item_id' => 'required|integer|exists:pos_order_items,id',
            'exchange_type' => ['required', Rule::in(GarmentsExchange::TYPES)],
            'reason' => 'nullable|string|max:500',
            'exchanged_with_variant_id' => 'nullable|integer|exists:product_variants,id',
            'price_difference' => 'nullable|numeric',
            'is_override' => 'nullable|boolean',
        ]);

        $item = PosOrderItem::with('variant', 'product')->findOrFail($data['pos_order_item_id']);
        $this->assertProductInActiveBusiness($item->product);

        // Exchange policy: block when outside the configured window unless an
        // admin explicitly overrides (is_override — this endpoint is admin-only).
        // window end = sale date + exchange_days (0 = same day only).
        $exchangeDays = (int) Setting::value('exchange_days', 7);
        $order = $item->order;
        $saleDate = $order?->created_at ?? $item->created_at;
        $windowEnd = $saleDate->copy()->addDays($exchangeDays)->endOfDay();
        $withinPolicy = now()->lte($windowEnd);

        if (! $withinPolicy && empty($data['is_override'])) {
            throw ValidationException::withMessages([
                'is_override' => "The exchange window is {$exchangeDays} day(s) and has passed. An admin override is required.",
            ]);
        }

        $variant = $item->variant;
        if (! $variant) {
            throw ValidationException::withMessages([
                'pos_order_item_id' => 'Only variant (size/colour) sales can be exchanged.',
            ]);
        }

        $exchange = DB::transaction(function () use ($data, $item, $variant, $request) {
            $qty = (float) $item->quantity;
            $isExchange = ($data['exchange_type'] ?? 'exchange') === 'exchange';

            // Return / exchange: restock the original variant + aggregate.
            $variant->stock_quantity = (int) $variant->stock_quantity + (int) $qty;
            $variant->save();
            $item->product->adjustStock((float) $qty, 'refund', 'Exchange/return '.($item->product->name), $request->user()->id, $request->user()->branch_id);

            $newVariantId = $data['exchanged_with_variant_id'] ?? null;
            $priceDiff = (float) ($data['price_difference'] ?? 0);

            if ($isExchange && $newVariantId) {
                $newVariant = ProductVariant::findOrFail($newVariantId);
                $this->assertProductInActiveBusiness($newVariant->product);
                // Deduct the replacement variant + aggregate.
                $newVariant->stock_quantity = max(0, (int) $newVariant->stock_quantity - (int) $qty);
                $newVariant->save();
                $newVariant->product->adjustStock(-(float) $qty, 'sale', 'Exchange replacement', $request->user()->id, $request->user()->branch_id);
                // Price difference = replacement price - original price (collect + / refund -).
                if ($priceDiff === 0.0) {
                    $priceDiff = round((float) $newVariant->price - (float) $variant->price, 2);
                }
            }

            $collected = $priceDiff > 0 ? $priceDiff : 0;
            $refund = $priceDiff < 0 ? abs($priceDiff) : 0;

            return GarmentsExchange::create([
                'pos_order_id' => $item->pos_order_id,
                'pos_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $variant->id,
                'exchange_type' => $data['exchange_type'],
                'reason' => $data['reason'] ?? null,
                'exchanged_with_variant_id' => $newVariantId,
                'price_difference' => $priceDiff,
                'refund_amount' => $refund,
                'collected_amount' => $collected,
                'is_override' => ! empty($data['is_override']),
                'override_by' => ! empty($data['is_override']) ? $request->user()->id : null,
                'status' => 'approved',
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Exchange recorded',
            'data' => $this->presentExchange($exchange->fresh('product:id,name', 'variant:id,name,size,color')),
        ], 201);
    }

    // ---- Tailoring ----------------------------------------------------------

    public function tailoringOrders(Request $request)
    {
        $query = TailoringOrder::with('customer:id,name,phone', 'product:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Tailoring orders retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($o) => $this->presentTailoring($o))->values(),
        ]);
    }

    public function storeTailoring(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'product_id' => 'nullable|integer|exists:products,id',
            'fabric_id' => 'nullable|integer|exists:garment_fabrics,id',
            'style_id' => 'nullable|integer|exists:garment_styles,id',
            'measurement_profile_id' => 'nullable|integer|exists:customer_measurement_profiles,id',
            'description' => 'nullable|string|max:500',
            'design_instructions' => 'nullable|string|max:1000',
            'quantity' => 'nullable|integer|min:1|max:500',
            'measurements' => 'nullable|array',
            'delivery_date' => 'nullable|date',
            'charges' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }
        $data['measurements'] = $this->resolveMeasurements($data);

        $order = TailoringOrder::create(array_merge($data, [
            'order_number' => $this->nextNumber('TLR'),
            'status' => 'received',
            'quantity' => $data['quantity'] ?? 1,
            'charges' => $data['charges'] ?? 0,
            'advance_paid' => $data['advance_paid'] ?? 0,
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()->id,
        ]));
        $order->recomputeBalance();

        if ((float) $order->advance_paid > 0) {
            \App\Models\GarmentOrderPayment::create([
                'business_type' => Setting::activeBusinessType(),
                'order_type' => 'tailoring',
                'order_id' => $order->id,
                'amount' => (float) $order->advance_paid,
                'method' => 'cash',
                'paid_at' => now(),
                'notes' => 'Advance on creation',
                'created_by' => $request->user()->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tailoring order created',
            'data' => $this->presentTailoring($order->fresh('customer:id,name', 'product:id,name')),
        ], 201);
    }

    public function updateTailoring(Request $request, TailoringOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate([
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'product_id' => 'nullable|integer|exists:products,id',
            'fabric_id' => 'nullable|integer|exists:garment_fabrics,id',
            'style_id' => 'nullable|integer|exists:garment_styles,id',
            'measurement_profile_id' => 'nullable|integer|exists:customer_measurement_profiles,id',
            'description' => 'nullable|string|max:500',
            'design_instructions' => 'nullable|string|max:1000',
            'quantity' => 'nullable|integer|min:1|max:500',
            'measurements' => 'nullable|array',
            'delivery_date' => 'nullable|date',
            'charges' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }
        if (empty($data['measurements'])) {
            unset($data['measurements']);
        }

        $order->update($data);
        $order->recomputeBalance();

        return response()->json([
            'success' => true,
            'message' => 'Tailoring order updated',
            'data' => $this->presentTailoring($order->fresh('customer:id,name', 'product:id,name')),
        ]);
    }

    public function tailoringStatus(Request $request, TailoringOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate(['status' => ['required', Rule::in(TailoringOrder::STATUSES)]]);
        $order->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Tailoring status updated',
            'data' => $this->presentTailoring($order->fresh('customer:id,name', 'product:id,name')),
        ]);
    }

    public function tailoringAdvance(Request $request, TailoringOrder $order)
    {
        $this->assertInActiveBusiness($order);

        $data = $request->validate(['amount' => 'required|numeric|gt:0']);
        $order->advance_paid = round((float) $order->advance_paid + (float) $data['amount'], 2);
        $order->recomputeBalance();
        \App\Models\GarmentOrderPayment::create([
            'business_type' => Setting::activeBusinessType(),
            'order_type' => 'tailoring',
            'order_id' => $order->id,
            'amount' => round((float) $data['amount'], 2),
            'method' => 'cash',
            'paid_at' => now(),
            'notes' => 'Advance payment',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Advance recorded',
            'data' => $this->presentTailoring($order->fresh('customer:id,name', 'product:id,name')),
        ]);
    }

    // ---- Variant stock + barcode --------------------------------------------

    /**
     * Per-variant stock list (size / colour matrix stock for the vertical).
     */
    public function variantStock(Request $request)
    {
        $query = ProductVariant::with('product:id,name,sku,business_type')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()));
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")
                ->orWhere('barcode', 'like', "%{$search}%"));
        }
        if ($request->boolean('low_stock')) {
            $query->whereHas('product', fn ($q) => $q->whereColumn('products.low_stock_threshold', '>=', 'product_variants.stock_quantity'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Variant stock retrieved',
            'data' => $query->orderBy('product_id')->orderBy('size')->orderBy('color')->limit(1000)->get(),
        ]);
    }

    /**
     * Adjust one variant's stock (both the variant and the product aggregate).
     */
    public function adjustVariantStock(Request $request, ProductVariant $variant)
    {
        $this->assertProductInActiveBusiness($variant->product);
        $data = $request->validate([
            'change' => 'required|integer|not_in:0',
            'reason' => 'nullable|string|max:255',
        ]);

        $change = (int) $data['change'];
        $newQty = (int) $variant->stock_quantity + $change;
        if ($newQty < 0) {
            throw ValidationException::withMessages([
                'change' => "Cannot reduce stock below zero (only {$variant->stock_quantity} left).",
            ]);
        }

        DB::transaction(function () use ($variant, $newQty, $change, $data, $request) {
            $variant->stock_quantity = $newQty;
            $variant->save();
            $variant->product->adjustStock(
                $change,
                $change > 0 ? 'restock' : 'adjustment',
                $data['reason'] ?? 'Variant stock adjustment',
                $request->user()->id,
                $request->user()->branch_id
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Variant stock updated',
            'data' => $variant->fresh(),
        ]);
    }

    /**
     * Ensure a variant has a unique barcode (generates one from the product
     * barcode/SKU when missing).
     */
    public function generateVariantBarcode(ProductVariant $variant)
    {
        $this->assertProductInActiveBusiness($variant->product);

        if (! $variant->barcode) {
            $base = $variant->product->barcode ?: ($variant->product->sku ?: 'GV'.$variant->product_id);
            $n = 1;
            do {
                $candidate = $base.'-'.$n;
                $exists = ProductVariant::where('barcode', $candidate)->exists();
                $n++;
            } while ($exists);
            $variant->barcode = $candidate;
            $variant->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Variant barcode ready',
            'data' => ['id' => $variant->id, 'barcode' => $variant->barcode, 'sku' => $variant->sku],
        ]);
    }

    // ---- Gift vouchers ------------------------------------------------------

    public function giftVouchers(Request $request)
    {
        $query = GiftVoucher::with('customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Gift vouchers retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($v) => $this->presentVoucher($v))->values(),
        ]);
    }

    public function storeGiftVoucher(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'issued_to' => 'nullable|string|max:150',
            'value' => 'required|numeric|gt:0',
            'expiry_date' => 'nullable|date|after_or_equal:today',
            'code' => 'nullable|string|max:64',
        ]);

        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);

        $voucher = GiftVoucher::create([
            'code' => $data['code'] ?? $this->nextNumber('GV'),
            'customer_id' => $data['customer_id'] ?? null,
            'issued_to' => $data['issued_to'] ?? null,
            'original_value' => $data['value'],
            'balance' => $data['value'],
            'issued_date' => now()->toDateString(),
            'expiry_date' => $data['expiry_date'] ?? null,
            'status' => 'active',
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Gift voucher issued',
            'data' => $this->presentVoucher($voucher->fresh('customer:id,name')),
        ], 201);
    }

    public function redeemGiftVoucher(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:64',
            'amount' => 'required|numeric|gt:0',
        ]);

        $voucher = GiftVoucher::where('code', $data['code'])->first();
        if (! $voucher) {
            throw ValidationException::withMessages(['code' => 'Voucher not found.']);
        }
        $this->assertInActiveBusiness($voucher);
        try {
            $voucher->redeem((float) $data['amount']);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voucher redeemed',
            'data' => $this->presentVoucher($voucher->fresh()),
        ]);
    }

    public function voidGiftVoucher(GiftVoucher $giftVoucher)
    {
        $this->assertInActiveBusiness($giftVoucher);

        $giftVoucher->update(['status' => 'void']);

        return response()->json([
            'success' => true,
            'message' => 'Gift voucher voided',
            'data' => $this->presentVoucher($giftVoucher->fresh()),
        ]);
    }

    // ---- Reports ------------------------------------------------------------

    /**
     * Size/colour-wise sales over a date range.
     */
    public function sizeColorSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('product_variants', 'product_variants.id', '=', 'pos_order_items.variant_id')
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->select(
                'product_variants.size',
                'product_variants.color',
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue')
            )
            ->groupBy('product_variants.size', 'product_variants.color')
            ->orderByDesc('revenue')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Size/colour sales retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * Collection-wise stock (by season tag): qty + value on hand.
     */
    public function collectionStock(Request $request)
    {
        $rows = Product::where(Setting::activeBusinessScope())
            ->whereNotNull('season')
            ->selectRaw('season, SUM(stock_quantity) as stock_quantity, SUM(stock_quantity * purchase_price) as stock_value')
            ->groupBy('season')
            ->orderBy('season')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Collection stock retrieved',
            'data' => ['rows' => $rows],
        ]);
    }

    /**
     * Exchange / return report.
     */
    public function exchangeReport(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = GarmentsExchange::whereBetween('created_at', [$from, $to])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Exchange report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'exchanges' => $rows->where('exchange_type', 'exchange')->count(),
                    'returns' => $rows->where('exchange_type', 'return')->count(),
                    'refunded' => round($rows->sum('refund_amount'), 2),
                    'collected' => round($rows->sum('collected_amount'), 2),
                    'overrides' => $rows->where('is_override', true)->count(),
                ],
                'rows' => $rows->map(fn ($e) => $this->presentExchange($e))->values(),
            ],
        ]);
    }

    /**
     * Dead stock: products with stock but no sales in the window.
     */
    public function deadStock(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:7|max:365']);
        $days = (int) ($data['days'] ?? 60);
        $cutoff = now()->subDays($days);

        $products = Product::where(Setting::activeBusinessScope())
            ->where('stock_quantity', '>', 0)
            ->whereDoesntHave('items', fn ($q) => $q->where('created_at', '>', $cutoff))
            ->with('category:id,name')
            ->orderByDesc('stock_quantity')
            ->limit(200)
            ->get()
            ->map(fn ($p) => [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'category' => $p->category?->name,
                'stock_quantity' => (float) $p->stock_quantity,
                'stock_value' => round((float) $p->stock_quantity * (float) $p->purchase_price, 2),
                'season' => $p->season,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Dead stock retrieved',
            'data' => ['days' => $days, 'products' => $products],
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }

    /**
     * A measurement profile supplies the measurements unless the order carries
     * its own copy (so later profile edits never rewrite history).
     */
    private function resolveMeasurements(array $data): ?array
    {
        if (! empty($data['measurements'])) {
            return $data['measurements'];
        }
        if (! empty($data['measurement_profile_id'])) {
            $profile = \App\Models\CustomerMeasurementProfile::find($data['measurement_profile_id']);

            return $profile?->measurements;
        }

        return null;
    }

    private function nextNumber(string $prefix): string
    {
        $base = $prefix.'-'.now()->format('ymd');
        $n = 0;
        while (($this->existsFor($prefix, $base.($n ? '-'.$n : '')))) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function existsFor(string $prefix, string $number): bool
    {
        return match ($prefix) {
            'TLR' => TailoringOrder::where('order_number', $number)->exists(),
            default => GiftVoucher::where('code', $number)->exists(),
        };
    }

    private function presentExchange(GarmentsExchange $e): array
    {
        return [
            'id' => $e->id,
            'pos_order_id' => $e->pos_order_id,
            'product' => $e->relationLoaded('product') && $e->product ? ['id' => $e->product->id, 'name' => $e->product->name] : null,
            'variant' => $e->relationLoaded('variant') && $e->variant ? ['id' => $e->variant->id, 'name' => $e->variant->name, 'size' => $e->variant->size, 'color' => $e->variant->color] : null,
            'exchange_type' => $e->exchange_type,
            'reason' => $e->reason,
            'exchanged_with' => $e->relationLoaded('exchangedWith') && $e->exchangedWith ? ['id' => $e->exchangedWith->id, 'name' => $e->exchangedWith->name] : null,
            'price_difference' => $e->price_difference,
            'refund_amount' => $e->refund_amount,
            'collected_amount' => $e->collected_amount,
            'is_override' => (bool) $e->is_override,
            'status' => $e->status,
            'created_at' => $e->created_at,
        ];
    }

    private function presentTailoring(TailoringOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'customer' => $o->relationLoaded('customer') && $o->customer ? ['id' => $o->customer->id, 'name' => $o->customer->name, 'phone' => $o->customer->phone] : null,
            'customer_name' => $o->customer_name,
            'customer_phone' => $o->customer_phone,
            'product' => $o->relationLoaded('product') && $o->product ? ['id' => $o->product->id, 'name' => $o->product->name] : null,
            'fabric_id' => $o->fabric_id,
            'style_id' => $o->style_id,
            'measurement_profile_id' => $o->measurement_profile_id,
            'description' => $o->description,
            'design_instructions' => $o->design_instructions,
            'quantity' => (int) $o->quantity,
            'measurements' => $o->measurements,
            'delivery_date' => $o->delivery_date?->toDateString(),
            'status' => $o->status,
            'charges' => $o->charges,
            'advance_paid' => $o->advance_paid,
            'balance_due' => $o->balance_due,
            'notes' => $o->notes,
            'created_at' => $o->created_at,
        ];
    }

    private function presentVoucher(GiftVoucher $v): array
    {
        return [
            'id' => $v->id,
            'code' => $v->code,
            'customer' => $v->relationLoaded('customer') && $v->customer ? ['id' => $v->customer->id, 'name' => $v->customer->name] : null,
            'issued_to' => $v->issued_to,
            'original_value' => $v->original_value,
            'balance' => $v->balance,
            'issued_date' => $v->issued_date?->toDateString(),
            'expiry_date' => $v->expiry_date?->toDateString(),
            'status' => $v->status,
            'redeemable' => $v->isRedeemable(),
        ];
    }
}
