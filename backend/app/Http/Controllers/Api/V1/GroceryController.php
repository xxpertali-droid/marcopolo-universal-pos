<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\DailyPrice;
use App\Models\DepositPackaging;
use App\Models\GroceryBundle;
use App\Models\Inventory;
use App\Models\PackagingDeposit;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\ShoppingList;
use App\Models\Unit;
use App\Models\Wastage;
use App\Services\AuditService;
use App\Services\Grocery\ScaleManager;
use App\Services\Grocery\ScaleUnavailableException;
use App\Services\Grocery\WeightBarcodeService;
use App\Services\UnitConversionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Grocery Store vertical module (gated by the `grocery_store` module flag):
 * unit conversion, weight barcodes, scale integration, bulk price updates,
 * customer khata / ration ledger, expiry/FEFO tracking, spoilage, bundles,
 * shopping lists, deposit packaging, daily prices and grocery reports.
 */
class GroceryController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private readonly UnitConversionService $units) {}

    /**
     * Unit conversion helper for the POS / product form.
     */
    public function convertUnit(Request $request)
    {
        $data = $request->validate([
            'value' => 'required|numeric',
            'from' => 'required|string|max:32',
            'to' => 'required|string|max:32',
            'custom_factors' => 'nullable|array',
            'custom_factors.*' => 'numeric|gt:0',
        ]);

        try {
            $converted = $this->units->convert(
                (float) $data['value'],
                $data['from'],
                $data['to'],
                $data['custom_factors'] ?? []
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Unit converted',
            'data' => [
                'value' => (float) $data['value'],
                'from' => $data['from'],
                'to' => $data['to'],
                'result' => $converted,
                'precision' => UnitConversionService::precision(),
            ],
        ]);
    }

    public function units()
    {
        app(UnitConversionService::class)->ensureSystemUnits();

        return response()->json([
            'success' => true,
            'message' => 'Grocery units retrieved',
            'data' => Unit::where(Setting::activeBusinessScope())
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * Parse a weight-embedded barcode (or report that it is a normal barcode).
     */
    public function parseWeightBarcode(Request $request, WeightBarcodeService $barcodes)
    {
        $data = $request->validate(['code' => 'required|string|max:128']);
        $parsed = $barcodes->parse($data['code']);
        $parsed['valid_check_digit'] = $barcodes->validCheckDigit($parsed['code']);

        return response()->json([
            'success' => true,
            'message' => 'Weight barcode parsed',
            'data' => $parsed,
        ]);
    }

    /**
     * Available scale drivers + hardware requirements. Never claims a
     * connection that does not exist.
     */
    public function scales(ScaleManager $scales)
    {
        return response()->json([
            'success' => true,
            'message' => 'Scale drivers retrieved',
            'data' => [
                'active' => $scales->activeKey(),
                'drivers' => $scales->catalog(),
                'note' => 'Manual weight entry is always available. Serial/TCP drivers require real configured hardware.',
            ],
        ]);
    }

    public function readScale(Request $request, ScaleManager $scales)
    {
        $data = $request->validate([
            'driver' => 'nullable|in:manual,serial,tcp',
            'manual_weight' => 'nullable|numeric|gt:0',
        ]);

        try {
            $driver = $scales->driver($data['driver'] ?? null);
            if ($driver->key() === 'manual') {
                if (empty($data['manual_weight'])) {
                    throw new ScaleUnavailableException('Enter a weight manually.');
                }
                $weight = round((float) $data['manual_weight'], 3);
            } else {
                if (! $driver->available()) {
                    throw new ScaleUnavailableException('The configured scale is not connected.');
                }
                $weight = $driver->readWeightKg();
            }
        } catch (ScaleUnavailableException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Scale weight read',
            'data' => ['weight_kg' => $weight, 'source' => $driver->key()],
        ]);
    }

    /**
     * Bulk price update — by category or explicit selection, using a percentage
     * or a fixed amount. `preview: true` returns the affected products and new
     * prices WITHOUT persisting; `preview: false` applies them.
     */
    public function bulkPriceUpdate(Request $request)
    {
        $data = $request->validate([
            'category_id' => 'nullable|integer|exists:categories,id',
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'integer|exists:products,id',
            'method' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => 'required|numeric',
            'preview' => 'sometimes|boolean',
        ]);

        if (! isset($data['category_id']) && empty($data['product_ids'])) {
            throw ValidationException::withMessages([
                'category_id' => 'Provide either a category or an explicit product selection.',
            ]);
        }

        $products = Product::query()->where(Setting::activeBusinessScope());

        if (! empty($data['product_ids'])) {
            $products->whereIn('id', $data['product_ids']);
        } else {
            $products->where('category_id', $data['category_id']);
        }

        $affected = $products->orderBy('name')->get();
        $method = $data['method'];
        $value = (float) $data['value'];

        $preview = $affected->map(fn (Product $p) => [
            'product_id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'old_price' => (float) $p->selling_price,
            'new_price' => $this->applyPriceChange((float) $p->selling_price, $method, $value),
        ]);

        $apply = ! isset($data['preview']) || ! $data['preview'];

        if ($apply) {
            foreach ($preview as $row) {
                Product::whereKey($row['product_id'])->update(['selling_price' => $row['new_price']]);
            }
            app(AuditService::class)->log(
                'grocery.bulk_price',
                $request->user()->id,
                ['method' => $method, 'value' => $value, 'count' => $preview->count(), 'category_id' => $data['category_id'] ?? null],
                'Bulk price update applied'
            );
        }

        return response()->json([
            'success' => true,
            'message' => $apply
                ? "Price updated for {$preview->count()} product(s)."
                : "Preview: {$preview->count()} product(s) would be updated.",
            'data' => [
                'applied' => $apply,
                'method' => $method,
                'value' => $value,
                'count' => $preview->count(),
                'products' => $preview,
            ],
        ]);
    }

    /**
     * Customer khata / ration monthly statement. Returns the opening balance,
     * the month's ledger entries (credit sales, payment receipts) and the
     * closing / outstanding balance. `month` defaults to the current month.
     */
    public function khataStatement(Request $request, Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $data = $request->validate([
            'month' => 'nullable|date_format:Y-m',
        ]);

        $month = $data['month'] ?? now()->format('Y-m');
        $start = Carbon::parse($month.'-01')->startOfDay();
        $end = $start->copy()->addMonth()->startOfDay();

        $opening = (float) CustomerLedgerEntry::where('customer_id', $customer->id)
            ->where('created_at', '<', $start)
            ->latest('id')
            ->value('balance_after') ?? 0.0;

        $entries = CustomerLedgerEntry::where('customer_id', $customer->id)
            ->whereBetween('created_at', [$start, $end])
            ->orderBy('created_at')
            ->get()
            ->map(fn (CustomerLedgerEntry $e) => [
                'id' => $e->id,
                'type' => $e->type,
                'amount' => (float) $e->amount,
                'balance_after' => (float) $e->balance_after,
                'reference' => $e->reference,
                'description' => $e->description,
                'created_at' => $e->created_at?->toDateTimeString(),
            ]);

        $closing = $entries->last()['balance_after'] ?? $opening;

        return response()->json([
            'success' => true,
            'message' => 'Khata statement retrieved',
            'data' => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone],
                'month' => $month,
                'opening_balance' => $opening,
                'closing_balance' => $closing,
                'outstanding' => $closing,
                'entries' => $entries,
            ],
        ]);
    }

    public function khataOutstanding()
    {
        $lastIds = CustomerLedgerEntry::selectRaw('customer_id, MAX(id) as last_id')
            ->whereHas('customer', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->groupBy('customer_id')
            ->pluck('last_id');

        $latest = CustomerLedgerEntry::whereIn('id', $lastIds)
            ->get()
            ->keyBy('customer_id');

        $rows = Customer::inActiveBusiness()
            ->whereHas('ledgerEntries')
            ->get()
            ->filter(fn (Customer $c) => isset($latest[$c->id]) && (float) $latest[$c->id]->balance_after > 0)
            ->map(fn (Customer $c) => [
                'customer_id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'outstanding' => (float) $latest[$c->id]->balance_after,
                'last_activity' => $latest[$c->id]->created_at?->toDateTimeString(),
            ])
            ->sortByDesc('outstanding')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Outstanding khata balances',
            'data' => $rows,
        ]);
    }

    /**
     * Products approaching expiry (within `days`, including already-expired stock
     * still on hand), plus batch-level lots for FEFO visibility.
     */
    public function nearExpiry(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
        ]);
        $days = (int) ($data['days'] ?? Product::EXPIRY_ALERT_DAYS);
        $cutoff = now()->addDays($days)->endOfDay();

        $products = Product::query()
            ->where(Setting::activeBusinessScope())
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $cutoff)
            ->where('stock_quantity', '>', 0)
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (Product $p) => [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'expiry_date' => $p->expiry_date?->toDateString(),
                'expiry_days_left' => $p->expiryDaysLeft(),
                'stock_quantity' => (float) $p->stock_quantity,
            ]);

        $batches = ProductBatch::query()
            ->with('product:id,name,sku')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $cutoff)
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (ProductBatch $b) => [
                'batch_id' => $b->id,
                'product_id' => $b->product_id,
                'product' => $b->product?->name,
                'batch_number' => $b->batch_number,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'days_left' => $b->expiry_date ? (int) now()->startOfDay()->diffInDays($b->expiry_date, false) : null,
                'quantity' => (float) $b->quantity,
                'cost_price' => (float) $b->cost_price,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Near-expiry products',
            'data' => ['days' => $days, 'products' => $products, 'batches' => $batches],
        ]);
    }

    /**
     * Fast / slow moving item report over a window.
     */
    public function movementReport(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'order' => ['nullable', Rule::in(['fast', 'slow'])],
            'limit' => 'nullable|integer|min:1|max:200',
        ]);
        $days = (int) ($data['days'] ?? 30);
        $order = $data['order'] ?? 'fast';
        $limit = (int) ($data['limit'] ?? 20);
        $since = now()->subDays($days)->startOfDay();

        $movement = PosOrderItem::query()
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->where('pos_order_items.created_at', '>=', $since)
            ->where(function ($q) {
                $type = Setting::activeBusinessType();
                $q->where('products.business_type', $type)->orWhereNull('products.business_type');
            })
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id as product_id, products.name, products.sku')
            ->selectRaw('SUM(pos_order_items.quantity) as quantity_sold')
            ->selectRaw('SUM(pos_order_items.line_total) as revenue')
            ->orderBy('quantity_sold', $order === 'fast' ? 'desc' : 'asc')
            ->limit($limit)
            ->get();

        $rows = $movement->map(fn ($row) => [
            'product_id' => $row->product_id,
            'name' => $row->name,
            'sku' => $row->sku,
            'quantity_sold' => round((float) $row->quantity_sold, 3),
            'revenue' => round((float) $row->revenue, 2),
            'stock_on_hand' => (float) Product::whereKey($row->product_id)->value('stock_quantity'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Item movement report',
            'data' => ['days' => $days, 'order' => $order, 'items' => $rows],
        ]);
    }

    /**
     * Weight-based sales report: sold weight by product / unit.
     */
    public function weightSalesReport(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->where('pos_orders.status', '!=', 'refunded')
            ->where(fn ($q) => $q->whereNotNull('pos_order_items.weight_kg')
                ->orWhereNotNull('pos_order_items.weight_value'))
            ->where('products.business_type', Setting::activeBusinessType())
            ->when(isset($data['from']), fn ($q) => $q->whereDate('pos_orders.created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('pos_orders.created_at', '<=', $data['to']))
            ->when(! isset($data['from']) && ! isset($data['to']), fn ($q) => $q->where('pos_orders.created_at', '>=', now()->subDays((int) ($data['days'] ?? 30))->startOfDay()));

        $rows = $query->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id as product_id, products.name, products.sku')
            ->selectRaw('SUM(COALESCE(pos_order_items.weight_kg, pos_order_items.weight_value, pos_order_items.quantity)) as weight_sold')
            ->selectRaw('SUM(pos_order_items.line_total) as revenue')
            ->orderByDesc('weight_sold')
            ->limit(200)
            ->get()
            ->map(fn ($r) => [
                'product_id' => $r->product_id,
                'name' => $r->name,
                'sku' => $r->sku,
                'weight_sold' => round((float) $r->weight_sold, 3),
                'revenue' => round((float) $r->revenue, 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Weight-based sales report',
            'data' => ['items' => $rows],
        ]);
    }

    /**
     * Product profitability: revenue, cost of goods, gross profit and margin.
     */
    public function profitabilityReport(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->leftJoin('product_batches', 'product_batches.id', '=', 'pos_order_items.batch_id')
            ->where('pos_orders.status', '!=', 'refunded')
            ->where('products.business_type', Setting::activeBusinessType())
            ->when(isset($data['from']), fn ($q) => $q->whereDate('pos_orders.created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('pos_orders.created_at', '<=', $data['to']))
            ->when(! isset($data['from']) && ! isset($data['to']), fn ($q) => $q->where('pos_orders.created_at', '>=', now()->subDays((int) ($data['days'] ?? 30))->startOfDay()));

        $rows = $query->groupBy('products.id', 'products.name', 'products.sku', 'products.purchase_price')
            ->selectRaw('products.id as product_id, products.name, products.sku')
            ->selectRaw('SUM(pos_order_items.quantity) as quantity_sold')
            ->selectRaw('SUM(pos_order_items.line_total) as revenue')
            ->selectRaw('SUM(pos_order_items.quantity * COALESCE(product_batches.cost_price, products.purchase_price)) as cost_of_goods')
            ->orderByDesc('revenue')
            ->limit(200)
            ->get()
            ->map(function ($r) {
                $revenue = round((float) $r->revenue, 2);
                $cost = round((float) $r->cost_of_goods, 2);

                return [
                    'product_id' => $r->product_id,
                    'name' => $r->name,
                    'sku' => $r->sku,
                    'quantity_sold' => round((float) $r->quantity_sold, 3),
                    'revenue' => $revenue,
                    'cost_of_goods' => $cost,
                    'gross_profit' => round($revenue - $cost, 2),
                    'margin_percent' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 2) : 0,
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Grocery profitability report',
            'data' => [
                'items' => $rows,
                'summary' => [
                    'revenue' => round($rows->sum('revenue'), 2),
                    'cost_of_goods' => round($rows->sum('cost_of_goods'), 2),
                    'gross_profit' => round($rows->sum('gross_profit'), 2),
                ],
            ],
        ]);
    }

    /**
     * Spoilage / wastage loss report.
     */
    public function spoilageReport(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = Wastage::query()
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when(isset($data['from']), fn ($q) => $q->whereDate('entry_date', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('entry_date', '<=', $data['to']))
            ->when(! isset($data['from']) && ! isset($data['to']), fn ($q) => $q->whereDate('entry_date', '>=', now()->subDays((int) ($data['days'] ?? 30))->toDateString()));

        $rows = $query->with('product:id,name,sku')->latest('entry_date')->limit(500)->get();

        $byType = $rows->groupBy(fn (Wastage $w) => $w->spoilage_type ?: 'other')->map(fn ($g, $type) => [
            'type' => $type,
            'quantity' => round($g->sum('quantity'), 3),
            'value' => round($g->sum('value'), 2),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Spoilage loss report',
            'data' => [
                'items' => $rows->map(fn (Wastage $w) => [
                    'id' => $w->id,
                    'product' => $w->product?->name,
                    'quantity' => (float) $w->quantity,
                    'reason' => $w->reason,
                    'spoilage_type' => $w->spoilage_type ?: 'other',
                    'value' => (float) $w->value,
                    'entry_date' => $w->entry_date?->toDateString(),
                ]),
                'by_type' => $byType,
                'summary' => [
                    'quantity' => round($rows->sum('quantity'), 3),
                    'value' => round($rows->sum('value'), 2),
                ],
            ],
        ]);
    }

    /**
     * Expiry loss: expired stock still on hand valued at cost.
     */
    public function expiryLossReport()
    {
        $batches = ProductBatch::query()
            ->with('product:id,name,sku,purchase_price,unit_id')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<', now()->startOfDay())
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (ProductBatch $b) => [
                'batch_id' => $b->id,
                'product_id' => $b->product_id,
                'product' => $b->product?->name,
                'batch_number' => $b->batch_number,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'quantity' => (float) $b->quantity,
                'cost_price' => (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0),
                'loss_value' => round((float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0), 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Expiry loss report',
            'data' => [
                'items' => $batches,
                'total_loss_value' => round($batches->sum('loss_value'), 2),
            ],
        ]);
    }

    /**
     * Inventory valuation for the active grocery business.
     */
    public function inventoryValuation(Request $request)
    {
        $data = $request->validate(['branch_id' => 'nullable|integer|exists:branches,id']);

        $products = Product::query()
            ->where(Setting::activeBusinessScope())
            ->when(isset($data['branch_id']), fn ($q) => $q->where(fn ($b) => $b->where('branch_id', $data['branch_id'])->orWhereNull('branch_id')))
            ->orderBy('name')
            ->get();

        $rows = $products->map(fn (Product $p) => [
            'product_id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'quantity' => (float) $p->stock_quantity,
            'purchase_price' => (float) $p->purchase_price,
            'valuation' => round((float) $p->stock_quantity * (float) $p->purchase_price, 2),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Grocery inventory valuation',
            'data' => [
                'items' => $rows,
                'total_value' => round($rows->sum('valuation'), 2),
            ],
        ]);
    }

    /**
     * Purchase price changes over time (from daily price rows and purchases).
     */
    public function purchasePriceChanges(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);
        $since = now()->subDays((int) ($data['days'] ?? 90))->toDateString();

        $rows = DailyPrice::query()
            ->with('product:id,name,sku')
            ->whereDate('price_date', '>=', $since)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderBy('price_date')
            ->orderBy('product_id')
            ->limit((int) ($data['limit'] ?? 200))
            ->get()
            ->groupBy('product_id')
            ->map(function ($group) {
                $first = $group->first();
                $last = $group->last();

                return [
                    'product_id' => $first->product_id,
                    'product' => $first->product?->name,
                    'sku' => $first->product?->sku,
                    'first_date' => $first->price_date?->toDateString(),
                    'last_date' => $last->price_date?->toDateString(),
                    'first_purchase_price' => (float) ($first->purchase_price ?? 0),
                    'last_purchase_price' => (float) ($last->purchase_price ?? 0),
                    'change' => round((float) ($last->purchase_price ?? 0) - (float) ($first->purchase_price ?? 0), 2),
                    'history' => $group->map(fn (DailyPrice $p) => [
                        'date' => $p->price_date?->toDateString(),
                        'purchase_price' => $p->purchase_price !== null ? (float) $p->purchase_price : null,
                        'selling_price' => $p->selling_price !== null ? (float) $p->selling_price : null,
                    ])->values(),
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Purchase price changes',
            'data' => ['items' => $rows],
        ]);
    }

    /**
     * Supplier performance: purchase value, order count, latest price per product.
     */
    public function supplierPerformance(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'product_id' => 'nullable|integer|exists:products,id',
        ]);
        $since = now()->subDays((int) ($data['days'] ?? 90))->toDateString();

        $query = PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->whereDate('purchases.purchase_date', '>=', $since)
            ->where('products.business_type', Setting::activeBusinessType())
            ->when(isset($data['product_id']), fn ($q) => $q->where('purchase_items.product_id', $data['product_id']));

        $rows = $query->groupBy('suppliers.id', 'suppliers.name')
            ->selectRaw('suppliers.id as supplier_id, suppliers.name as supplier')
            ->selectRaw('COUNT(DISTINCT purchases.id) as orders')
            ->selectRaw('SUM(purchase_items.line_total) as purchase_value')
            ->selectRaw('AVG(purchase_items.unit_cost) as avg_unit_cost')
            ->selectRaw('MAX(purchases.purchase_date) as last_purchase')
            ->orderByDesc('purchase_value')
            ->limit(100)
            ->get()
            ->map(fn ($r) => [
                'supplier_id' => $r->supplier_id,
                'supplier' => $r->supplier,
                'orders' => (int) $r->orders,
                'purchase_value' => round((float) $r->purchase_value, 2),
                'avg_unit_cost' => round((float) $r->avg_unit_cost, 2),
                'last_purchase' => $r->last_purchase,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Supplier performance report',
            'data' => ['items' => $rows],
        ]);
    }

    /**
     * Category sales for the grocery catalog.
     */
    public function categorySales(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('pos_orders.status', '!=', 'refunded')
            ->where('products.business_type', Setting::activeBusinessType())
            ->when(isset($data['from']), fn ($q) => $q->whereDate('pos_orders.created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('pos_orders.created_at', '<=', $data['to']))
            ->when(! isset($data['from']) && ! isset($data['to']), fn ($q) => $q->where('pos_orders.created_at', '>=', now()->subDays((int) ($data['days'] ?? 30))->startOfDay()));

        $rows = $query->groupBy('categories.id', 'categories.name')
            ->selectRaw('categories.id as category_id, COALESCE(categories.name, "Uncategorised") as category')
            ->selectRaw('SUM(pos_order_items.quantity) as quantity_sold')
            ->selectRaw('SUM(pos_order_items.line_total) as revenue')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'category_id' => $r->category_id,
                'category' => $r->category,
                'quantity_sold' => round((float) $r->quantity_sold, 3),
                'revenue' => round((float) $r->revenue, 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Category sales report',
            'data' => ['items' => $rows],
        ]);
    }

    /**
     * Daily grocery sales trend.
     */
    public function dailySales(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = PosOrder::query()
            ->where('status', '!=', 'refunded')
            ->whereHas('items.product', fn ($q) => $q->where('products.business_type', Setting::activeBusinessType()))
            ->when(isset($data['from']), fn ($q) => $q->whereDate('created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('created_at', '<=', $data['to']))
            ->when(! isset($data['from']) && ! isset($data['to']), fn ($q) => $q->where('created_at', '>=', now()->subDays((int) ($data['days'] ?? 30))->startOfDay()));

        $rows = $query->groupBy(DB::raw('DATE(created_at)'))
            ->selectRaw('DATE(created_at) as date, COUNT(*) as orders, SUM(total) as revenue, SUM(discount_amount) as discounts')
            ->orderBy('date')
            ->get()
            ->map(fn ($r) => [
                'date' => (string) $r->date,
                'orders' => (int) $r->orders,
                'revenue' => round((float) $r->revenue, 2),
                'discounts' => round((float) $r->discounts, 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Daily grocery sales report',
            'data' => [
                'items' => $rows,
                'total_revenue' => round($rows->sum('revenue'), 2),
                'total_orders' => (int) $rows->sum('orders'),
            ],
        ]);
    }

    /**
     * Stock movement report for the grocery vertical.
     */
    public function stockMovement(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        $query = \App\Models\StockAdjustment::query()
            ->with('product:id,name,sku,unit_id', 'product.unit')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when(isset($data['product_id']), fn ($q) => $q->where('product_id', $data['product_id']))
            ->when(isset($data['from']), fn ($q) => $q->whereDate('created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->whereDate('created_at', '<=', $data['to']))
            ->latest()
            ->limit((int) ($data['limit'] ?? 200));

        $rows = $query->get()->map(fn ($m) => [
            'id' => $m->id,
            'date' => $m->created_at?->toDateTimeString(),
            'product_id' => $m->product_id,
            'product' => $m->product?->name,
            'unit' => $m->product?->unit?->symbol,
            'type' => $m->type,
            'quantity_change' => (float) $m->quantity_change,
            'stock_before' => (float) $m->stock_before,
            'stock_after' => (float) $m->stock_after,
            'reason' => $m->reason,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Grocery stock movement report',
            'data' => ['items' => $rows],
        ]);
    }

    /**
     * Grocery bundles (fixed-price multi-product packs).
     */
    public function bundles()
    {
        $rows = GroceryBundle::with('items.product:id,name,sku,unit_id', 'items.product.unit')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'message' => 'Grocery bundles retrieved', 'data' => $rows]);
    }

    public function storeBundle(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'sku' => 'nullable|string|max:64',
            'price' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);

        foreach ($data['items'] as $item) {
            $this->assertProductIdInActiveBusiness((int) $item['product_id']);
        }

        $bundle = DB::transaction(function () use ($data) {
            $bundle = GroceryBundle::create([
                'name' => $data['name'],
                'sku' => $data['sku'] ?? null,
                'price' => $data['price'],
                'is_active' => $data['is_active'] ?? true,
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
            ]);
            foreach ($data['items'] as $item) {
                $bundle->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                ]);
            }

            return $bundle;
        });

        return response()->json([
            'success' => true,
            'message' => 'Grocery bundle created',
            'data' => $bundle->load('items.product:id,name,sku'),
        ], 201);
    }

    /**
     * Customer shopping lists.
     */
    public function shoppingLists(Request $request)
    {
        $data = $request->validate(['customer_id' => 'nullable|integer|exists:customers,id']);

        $rows = ShoppingList::with('items.product:id,name,sku', 'customer:id,name')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when(isset($data['customer_id']), fn ($q) => $q->where('customer_id', $data['customer_id']))
            ->latest()
            ->limit(100)
            ->get();

        return response()->json(['success' => true, 'message' => 'Shopping lists retrieved', 'data' => $rows]);
    }

    public function storeShoppingList(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'name' => 'required|string|max:150',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.product_name' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|numeric|gt:0',
            'items.*.unit' => 'nullable|string|max:32',
            'items.*.notes' => 'nullable|string|max:255',
        ]);

        $this->assertCustomerIdInActiveBusiness(isset($data['customer_id']) ? (int) $data['customer_id'] : null);
        $this->assertItemsProductsInActiveBusiness($data['items'] ?? []);

        $list = DB::transaction(function () use ($data) {
            $list = ShoppingList::create([
                'customer_id' => $data['customer_id'] ?? null,
                'name' => $data['name'],
                'status' => 'open',
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
            ]);
            foreach ($data['items'] as $item) {
                $product = isset($item['product_id']) ? Product::find($item['product_id']) : null;
                $list->items()->create([
                    'product_id' => $product?->id,
                    'product_name' => $product?->name ?? ($item['product_name'] ?? 'Item'),
                    'quantity' => $item['quantity'] ?? 1,
                    'unit' => $item['unit'] ?? $product?->unit?->symbol,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            return $list;
        });

        return response()->json([
            'success' => true,
            'message' => 'Shopping list created',
            'data' => $list->load('items.product:id,name,sku'),
        ], 201);
    }

    public function updateShoppingListItem(Request $request, \App\Models\ShoppingListItem $item)
    {
        // Items carry no business_type — ownership is derived from their list.
        if ($item->list) {
            $this->assertInActiveBusiness($item->list);
        }

        $data = $request->validate([
            'quantity' => 'nullable|numeric|gt:0',
            'checked' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
        ]);
        $item->update($data);

        return response()->json(['success' => true, 'message' => 'Shopping list item updated', 'data' => $item->fresh()]);
    }

    /**
     * Deposit packaging catalog + customer deposit issues/returns.
     */
    public function packaging()
    {
        $rows = DepositPackaging::where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'message' => 'Deposit packaging retrieved', 'data' => $rows]);
    }

    public function storePackaging(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'packaging_type' => 'nullable|in:crate,bottle,bag,box,container,other',
            'deposit_amount' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $row = DepositPackaging::create([
            ...$data,
            'packaging_type' => $data['packaging_type'] ?? 'crate',
            'business_type' => Setting::activeBusinessType(),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['success' => true, 'message' => 'Deposit packaging created', 'data' => $row], 201);
    }

    public function deposits(Request $request)
    {
        $rows = PackagingDeposit::with('customer:id,name,phone', 'packaging:id,name,packaging_type,deposit_amount')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->latest()
            ->limit(200)
            ->get();

        return response()->json(['success' => true, 'message' => 'Packaging deposits retrieved', 'data' => $rows]);
    }

    public function storeDeposit(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'deposit_packaging_id' => 'required|integer|exists:deposit_packaging,id',
            'quantity' => 'required|numeric|gt:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $packaging = DepositPackaging::findOrFail($data['deposit_packaging_id']);
        $customer = Customer::findOrFail($data['customer_id']);
        $this->assertCustomerInActiveBusiness($customer);

        $deposit = PackagingDeposit::create([
            'customer_id' => $customer->id,
            'deposit_packaging_id' => $packaging->id,
            'quantity' => round((float) $data['quantity'], 3),
            'deposit_amount' => round((float) $packaging->deposit_amount * (float) $data['quantity'], 2),
            'status' => 'issued',
            'business_type' => Setting::activeBusinessType(),
            'user_id' => $request->user()->id,
            'issued_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['success' => true, 'message' => 'Packaging deposit issued', 'data' => $deposit->load('packaging', 'customer:id,name')], 201);
    }

    public function returnDeposit(Request $request, PackagingDeposit $deposit)
    {
        $this->assertInActiveBusiness($deposit);

        if ($deposit->status === 'returned') {
            return response()->json(['success' => false, 'message' => 'Deposit already returned.'], 422);
        }
        $deposit->update(['status' => 'returned', 'returned_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Packaging deposit returned', 'data' => $deposit->fresh()]);
    }

    /**
     * Daily price management.
     */
    public function dailyPrices(Request $request)
    {
        $data = $request->validate([
            'date' => 'nullable|date',
            'days' => 'nullable|integer|min:1|max:365',
        ]);

        $query = DailyPrice::with('product:id,name,sku')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->orderByDesc('price_date');

        if (isset($data['date'])) {
            $query->whereDate('price_date', $data['date']);
        } elseif (isset($data['days'])) {
            $query->whereDate('price_date', '>=', now()->subDays((int) $data['days'])->toDateString());
        } else {
            $query->whereDate('price_date', now()->toDateString());
        }

        return response()->json(['success' => true, 'message' => 'Daily prices retrieved', 'data' => $query->limit(500)->get()]);
    }

    public function storeDailyPrice(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'price_date' => 'nullable|date',
            'purchase_price' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $product = Product::findOrFail($data['product_id']);
        $this->assertProductInActiveBusiness($product);

        $date = $data['price_date'] ?? now()->toDateString();
        $row = DailyPrice::updateOrCreate(
            ['product_id' => $product->id, 'price_date' => $date],
            [
                'purchase_price' => $data['purchase_price'] ?? $product->purchase_price,
                'selling_price' => $data['selling_price'] ?? $product->selling_price,
                'business_type' => Setting::activeBusinessType(),
                'user_id' => $request->user()->id,
                'notes' => $data['notes'] ?? null,
            ]
        );

        if (array_key_exists('selling_price', $data) && $data['selling_price'] !== null) {
            $product->update(['selling_price' => $data['selling_price']]);
        }
        if (array_key_exists('purchase_price', $data) && $data['purchase_price'] !== null) {
            $product->update(['purchase_price' => $data['purchase_price']]);
        }

        return response()->json(['success' => true, 'message' => 'Daily price saved', 'data' => $row->load('product:id,name,sku')], 201);
    }

    private function applyPriceChange(float $current, string $method, float $value): float
    {
        $new = $method === 'percent'
            ? $current * (1 + $value / 100)
            : $current + $value;

        return round(max(0, $new), 2);
    }
}
