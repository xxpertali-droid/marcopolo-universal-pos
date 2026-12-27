<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Grocery Store vertical module (gated by the `grocery_store` module flag):
 * bulk price updates, customer khata / ration ledger, expiry tracking reports
 * and fast/slow moving item reports.
 *
 * Product queries are scoped to the ACTIVE business type so a grocery install
 * never touches another vertical's catalog. Customers are global (no
 * business_type column), matching the rest of the app.
 */
class GroceryController extends Controller
{
    use GuardsBusinessType;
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

        $apply = ! empty($data['preview']) ? false : true;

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

        // Opening balance = the last ledger balance BEFORE the month starts.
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

    /**
     * Outstanding (unpaid) khata balances across customers — the "who owes us"
     * list. Returns every customer whose latest ledger balance is positive.
     */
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
     * still on hand). Returns the days left so the dashboard can badge them.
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

        return response()->json([
            'success' => true,
            'message' => 'Near-expiry products',
            'data' => ['days' => $days, 'products' => $products],
        ]);
    }

    /**
     * Fast / slow moving item report over a window. `order=fast` (most sold
     * first) or `order=slow` (least sold first). Includes revenue and stock on
     * hand so the store can spot dead stock and hot movers.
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

        // Aggregate sold quantity per product within the window, scoped to the
        // active business's products (pos_order_items carry product_id).
        $movement = PosOrderItem::query()
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->where('pos_order_items.created_at', '>=', $since)
            ->where(function ($q) {
                // Scoped to the active business, treating untagged as belonging.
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
     * Apply a price change: percent (of current) or fixed amount (added).
     * The result is never allowed to go below zero.
     */
    private function applyPriceChange(float $current, string $method, float $value): float
    {
        $new = $method === 'percent'
            ? $current * (1 + $value / 100)
            : $current + $value;

        return round(max(0, $new), 2);
    }
}
