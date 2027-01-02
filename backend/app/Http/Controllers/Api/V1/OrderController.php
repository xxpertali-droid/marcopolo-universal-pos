<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreOrderRequest;
use App\Models\CashRegister;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosOrderItemModifier;
use App\Models\PosOrderDeal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\Customer;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Services\AccountService;
use App\Services\AuditService;
use App\Services\CurrencyService;
use App\Services\PaymentService;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public const TAX_RATE = 0.0875;

    /**
     * Recent POS orders (newest first) with item counts.
     */
    public function index()
    {
        $orders = PosOrder::inActiveBusiness()->withCount('items')
            // Eager-load the customer too: the map below reads $order->customer
            // for every row, which otherwise fires one lazy-load query per order
            // (20 orders → 20 extra queries).
            ->with(['user:id,name', 'customer:id,name'])
            ->latest()
            ->limit(20)
            ->get()
            ->map(function (PosOrder $order) {
                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer' => $order->customer?->name ?? $order->user?->name ?? 'Walk-in',
                    'items' => $order->items_count,
                    'subtotal' => $order->subtotal,
                    'tax' => $order->tax,
                    'discount_amount' => $order->discount_amount,
                    'total' => $order->total,
                    'currency' => $order->currency,
                    'exchange_rate' => $order->exchange_rate,
                    'display_total' => $order->displayTotal(),
                    'payment_method' => $order->payment_method,
                    'status' => $order->status,
                    'created_at' => $order->created_at,
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Orders retrieved successfully',
            'data' => $orders,
        ]);
    }

    /**
     * Full detail for one order (items, customer, cashier) — used by refunds/returns.
     */
    public function show(PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        return response()->json([
            'success' => true,
            'message' => 'Order retrieved',
            'data' => $order->load('items.modifiers', 'customer:id,name,phone', 'user:id,name'),
        ]);
    }

    /**
     * Refund an order: restore stock, reverse any customer credit, mark refunded.
     */
    public function refund(Request $request, PosOrder $order)
    {
        $this->assertInActiveBusiness($order);

        if ($order->status === 'refunded') {
            return response()->json([
                'success' => false,
                'message' => 'This order has already been refunded.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($request, $order) {
                $order->load('items');
                $reason = $request->input('reason', 'Refund '.$order->order_number);

                foreach ($order->items as $item) {
                    $product = Product::find($item->product_id);
                    $baseQty = round((float) $item->quantity, 3);
                    if ($product) {
                        // Unit conversions mean the aggregate was decremented by the
                        // BASE quantity while the line stores the SOLD quantity; the
                        // refund must therefore add back the same base quantity the
                        // sale removed (the serials/batches/variants below are per
                        // sold unit, matching how the sale handled them).
                        $restoreQty = $baseQty;
                        $product->adjustStock($restoreQty, 'refund', $reason, $request->user()->id, $order->branch_id);
                    }
                    // Variant-tracked lines: the sale decremented the variant's own
                    // stock in addition to the aggregate, so the refund must put it
                    // back too — otherwise the variant stays permanently short.
                    if (! empty($item->variant_id)) {
                        $variant = ProductVariant::find($item->variant_id);
                        if ($variant) {
                            $variant->stock_quantity = round((float) $variant->stock_quantity + (float) $item->quantity, 3);
                            $variant->save();
                        }
                    }
                    // Batch-tracked lines: the sale may have drawn from several
                    // FEFO lots; restore every split exactly to its original lot.
                    app(\App\Services\Grocery\FefoBatchService::class)->restoreForRefund($item);
                    // Serial-tracked items: the returned unit physically comes
                    // back to the store, so its serial is re-sellable again.
                    // Without this a refunded electronics unit stays marked
                    // `sold` forever (serial-stock drift).
                    $returnedSerials = ProductSerial::where('pos_order_item_id', $item->id)
                        ->where('status', ProductSerial::SOLD)
                        ->get();
                    foreach ($returnedSerials as $returnedSerial) {
                        $returnedSerial->update([
                            'status' => ProductSerial::IN_STOCK,
                            'pos_order_item_id' => null,
                            'customer_id' => null,
                            'final_status' => null,
                        ]);
                        app(\App\Services\Electronics\DeviceLifecycleService::class)->record(
                            $returnedSerial,
                            'returned',
                            'Returned on refund of order '.$order->order_number,
                            ['order_id' => $order->id, 'order_number' => $order->order_number],
                            $request->user()?->id
                        );
                    }
                }

                // Restaurant: a sale deducted the RECIPE ingredients (not just the
                // finished product). Return them so a refund restores both. Lines
                // already cancelled were reversed at cancellation and are skipped.
                if (\App\Support\BusinessType::activeModuleEnabled('recipes')) {
                    app(RestaurantService::class)->reverseOrderDeduction($order, $request->user()->id, $order->branch_id);
                }

                if ($order->customer_id && (float) $order->credit_amount > 0) {
                    $customer = Customer::find($order->customer_id);
                    if ($customer) {
                        $ref = 'REF-'.$order->order_number;
                        $customer->receivePayment(
                            (float) $order->credit_amount,
                            $ref,
                            'Refund reversal '.$order->order_number,
                            $request->user()->id
                        );
                    }
                }

                // Reverse this sale's loyalty points: claw back what was earned
                // (never below zero) and return what was redeemed.
                if ($order->customer_id) {
                    $customer = Customer::find($order->customer_id);
                    if ($customer) {
                        $customer->reverseLoyaltyForReference($order->order_number, $request->user()->id);
                    }
                }

                // A split/multi-method sale recorded tender lines (Payment rows);
                // reverse each to its own account and mark them refunded. A
                // single-method sale (no tenders) uses the legacy reversal.
                if ($order->payments()->where('status', 'paid')->exists()) {
                    $this->reverseSplitSaleLedger($order, $request->user());
                    $order->payments()->where('status', 'paid')->update(['status' => 'refunded']);
                } else {
                    $this->reverseSaleLedger(
                        $order,
                        $order->payment_method,
                        (float) $order->total,
                        (float) $order->paid_amount,
                        (float) $order->credit_amount,
                        $request->user()
                    );
                }

                $order->update(['status' => 'refunded']);
            });
        } catch (\Throwable $e) {
            report($e); // log the real cause server-side; never leak it to the client
            return response()->json([
                'success' => false,
                'message' => 'Could not refund this order.',
            ], 500);
        }

        \App\Events\RefundProcessed::dispatch($order, $request->user());
        app(AuditService::class)->log('order.refunded', $request->user()->id, ['order_number' => $order->order_number, 'total' => $order->total], 'Order refunded', PosOrder::class, $order->id);

        return response()->json([
            'success' => true,
            'message' => "Order {$order->order_number} refunded. Stock restored.",
            'data' => $order->fresh('items', 'customer:id,name'),
        ]);
    }

    /**
     * Ring up a sale: validate stock, decrement it, and store the order.
     *
     * An optional `client_ref` (a UUID generated by the offline POS) makes the
     * write idempotent: re-sending the same ref returns the existing order
     * instead of creating a duplicate transaction (offline sync retries).
     */
    public function store(StoreOrderRequest $request)
    {
        $clientRef = $request->input('client_ref');
        if ($clientRef) {
            // M1 (security-reviewer, 2026-12-15): the idempotency lookup must be
            // business-scoped. Without it, a client could send another business
            // type's `client_ref` and read that order's data (cross-type leak).
            $existing = PosOrder::inActiveBusiness()->where('client_ref', $clientRef)->first();
            if ($existing) {
                return response()->json([
                    'success' => true,
                    'message' => "Order {$existing->order_number} already recorded",
                    'data' => $existing->load('items'),
                ], 200);
            }
        }

        try {
            // Invoice numbers are allocated from a row-locked sequence (see
            // InvoiceNumberService) so concurrent sales never collide, and the
            // whole sale is wrapped in a bounded retry as a safety net.
            $order = app(\App\Services\InvoiceNumberService::class)->withRetry(
                function (callable $allocateNumber) use ($request, $clientRef) {
                    return $this->createSale($request, $clientRef, $allocateNumber);
                }
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            // L5 (security-reviewer, 2026-12-15): a client_ref idempotency race —
            // two offline devices retry the same ref concurrently. The unique
            // index lets only one insert win; the loser's insert violates
            // client_ref uniqueness and the bounded retry exhausts itself. In
            // that window the winning order is now committed, so resolve the
            // conflict by returning the business-scoped existing order instead
            // of surfacing a 500. No order is ever double-created (unique index).
            if ($clientRef) {
                $existing = PosOrder::inActiveBusiness()->where('client_ref', $clientRef)->first();
                if ($existing) {
                    return response()->json([
                        'success' => true,
                        'message' => "Order {$existing->order_number} already recorded",
                        'data' => $existing->load('items'),
                    ], 200);
                }
            }
            throw $e;
        }

        // Real business event -> in-app notifications (post-commit).
        \App\Events\SaleCompleted::dispatch($order, $request->user());
        app(AuditService::class)->log('order.created', $request->user()->id, ['order_number' => $order->order_number, 'total' => $order->total, 'method' => $order->payment_method], 'Sale completed', PosOrder::class, $order->id);

        return response()->json([
            'success' => true,
            'message' => "Order {$order->order_number} completed successfully",
            // Eager-load modifiers with the items: the serialized line exposes
            // `modifiers_total` / `effective_total`, which otherwise lazy-load
            // modifiers once PER item (N+1 on every checkout response).
            'data' => $order->load('items.modifiers'),
        ], 201);
    }

    /**
     * The transactional body of a sale. Extracted so InvoiceNumberService can
     * retry the whole unit of work with a fresh invoice number on collision.
     */
    private function createSale(StoreOrderRequest $request, ?string $clientRef, callable $allocateNumber): PosOrder
    {
        return DB::transaction(function () use ($request, $clientRef, $allocateNumber) {
                // Allocate the invoice number INSIDE the sale transaction so a
                // rollback also rolls back the sequence increment — a failed sale
                // never burns a number (no gaps). On a rare order_number collision
                // the bounded retry re-allocates a fresh number.
                $orderNumber = $allocateNumber();
                $lines = collect($request->validated('items'));
                $branchId = $request->user()->branch_id;

                // Grocery safety: expired stock is blocked by default. The setting
                // may be turned off for a non-food/non-expiry vertical, but for
                // grocery (and every other default install) it remains strict.
                $blockExpired = (string) Setting::value('block_expired_sales', '1') !== '0';
                // Pharmacy safety rule: the medical vertical can configure whether
                // expired stock is blocked (`pharmacy_block_expired_sales`,
                // default strict = block). This overrides the generic grocery
                // toggle for the medical vertical only.
                if (\App\Services\Pharmacy\PharmacyGuard::active()) {
                    $blockExpired = \App\Services\Pharmacy\PharmacyGuard::blocksExpiredSales();
                }
                // Bakery end-of-day discount rules apply to every line of a sale
                // when the `discount_rules` module is active (bakery-unique).
                $applyBakeryDiscount = \App\Support\BusinessType::activeModuleEnabled('discount_rules');
                // Wholesale minimum-order enforcement (feature-flag gated).
                $applyMinOrder = \App\Support\BusinessType::activeFlagEnabled('min_order_enabled');
                // Resolve the customer early so price-level (Retail/Wholesale/
                // Dealer) billing can pick the right price per line. Ownership:
                // a customer explicitly tagged with another business type is
                // rejected (an untagged/shared customer book belongs everywhere).
                $customerId = $request->input('customer_id');
                $customer = $customerId ? Customer::find($customerId) : null;
                if ($customer && ! $this->belongsToActiveBusiness($customer->business_type)) {
                    throw ValidationException::withMessages([
                        'customer_id' => 'This customer belongs to another business type.',
                    ]);
                }
                // M2 (security-reviewer, 2026-12-15): cross-business foreign refs.
                // `waiter_id` (users) and `kitchen_station_id` (kitchen_stations)
                // now carry a business_type column, so a client scoped to one
                // vertical must never reference another vertical's waiter/station.
                // restaurant_tables is a genuinely shared table (no column), so
                // table ownership is enforced by the vertical gate itself.
                $waiterId = $request->input('waiter_id');
                if ($waiterId) {
                    $waiterType = \App\Models\User::whereKey($waiterId)->value('business_type');
                    if (! $this->belongsToActiveBusiness($waiterType)) {
                        throw ValidationException::withMessages([
                            'waiter_id' => 'This waiter belongs to another business type.',
                        ]);
                    }
                }
                $stationId = $request->input('kitchen_station_id');
                if ($stationId) {
                    $stationType = \App\Models\KitchenStation::whereKey($stationId)->value('business_type');
                    if (! $this->belongsToActiveBusiness($stationType)) {
                        throw ValidationException::withMessages([
                            'kitchen_station_id' => 'This kitchen station belongs to another business type.',
                        ]);
                    }
                }
                $products = Product::whereIn('id', $lines->pluck('product_id'))
                    // Eager loads used per line below: the base unit (linePricing),
                    // branch allocations (availableAt), and menu modifiers
                    // (resolveLineModifiers). Without them each product fired its
                    // own unit/branch_stock/modifier_groups query (N+1 per line).
                    ->with(['productUnits', 'unit', 'branchStock', 'modifierGroups.options'])
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                // Any variants referenced by the lines (locked so a concurrent
                // sale cannot oversell a variant). Skip the query entirely when
                // no line carries a variant.
                $variantIds = $lines->pluck('variant_id')->filter()->unique();
                $variants = $variantIds->isEmpty()
                    ? collect()
                    : ProductVariant::whereIn('id', $variantIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                // One query for all in-stock batches of the ordered products.
                // From it we derive:
                //   - $batches (FEFO pool): non-expired, non-recalled,
                //     non-quarantined lots per product, oldest expiry first;
                //   - $batchTrackedProductIds: every product that has ANY batch
                //     row, regardless of expiry/recall. A product with any batch
                //     rows is managed strictly by lot (never by aggregate stock),
                //     so an all-expired pool must refuse the sale rather than
                //     silently falling back to aggregate stock (see the deduction
                //     loop — an expired batch is never sold).
                // Previously this was two queries over the same table.
                $allBatches = ProductBatch::whereIn('product_id', $lines->pluck('product_id'))
                    ->where('quantity', '>', 0)
                    ->orderByRaw('expiry_date is null, expiry_date asc')
                    ->orderBy('id')
                    ->get();
                $batchTrackedProductIds = $allBatches->pluck('product_id')->unique();
                $expiryFloor = now()->startOfDay();
                $batches = $allBatches
                    ->filter(fn ($b) => $b->recalled_at === null
                        && $b->quarantined_at === null
                        && ($b->expiry_date === null || $b->expiry_date >= $expiryFloor))
                    ->groupBy('product_id');

                // Pharmacy (medical vertical only): the single dispensing-safety
                // gate. Prescription-only / controlled medicines need a valid,
                // verified prescription that includes them; an active but
                // unverified prescription needs a pharmacist; expired stock is
                // blocked according to the configured safety rule. The gate is
                // a no-op for every other vertical.
                $pharmacy = app(\App\Services\Pharmacy\PharmacyGuard::class);
                $isPharmacy = $pharmacy::active();
                $pharmacyErrors = [];

                $prescription = null;
                $prescriptionItems = [];
                if ($request->filled('prescription_id')) {
                    $prescription = \App\Models\Prescription::find($request->input('prescription_id'));
                    if ($prescription && ! $this->prescriptionBelongsToActiveBusiness($prescription)) {
                        throw ValidationException::withMessages([
                            'prescription_id' => 'This prescription belongs to another business type.',
                        ]);
                    }
                    $prescriptionItems = (array) ($prescription?->items ?? []);
                }

                if ($isPharmacy) {
                    // Resolve the medicines on the sale once for the safety rules.
                    $saleProducts = $lines->map(fn ($l) => $products->get($l['product_id']))->filter()->values()->all();
                    $pharmacyErrors = $pharmacy->validatePrescription($prescription ?? null, $saleProducts);
                    $pharmacyErrors = array_merge($pharmacyErrors, $pharmacy->validatePrescriptionCoverage($prescription ?? null, $saleProducts));

                    if ($pharmacy::requiresPharmacist() && ! $pharmacy::userIsPharmacist($request->user())) {
                        $pharmacyErrors[] = 'A pharmacist must authorise this sale.';
                    }

                    // A named authorising pharmacist must be a real user of the
                    // active business (never a cross-business user reference).
                    if ($request->filled('pharmacist_id')) {
                        $pharmacistType = \App\Models\User::whereKey($request->input('pharmacist_id'))->value('business_type');
                        if (! $this->belongsToActiveBusiness($pharmacistType)) {
                            $pharmacyErrors[] = 'The authorising pharmacist belongs to another business type.';
                        }
                    }

                    if (! empty($pharmacyErrors)) {
                        throw ValidationException::withMessages(['items' => $pharmacyErrors[0]]);
                    }

                    // A controlled / narcotic medicine additionally requires the
                    // patient identity + prescriber (checked after the sale is
                    // written, in the controlled-drug register block below).
                    $interactionWarnings = $pharmacy->interactionWarnings($saleProducts);
                } else {
                    $interactionWarnings = [];
                }

                // Effective unit price for a line is resolved by linePricing()
                // (variant override, weighable price-per-kg, or per-unit price).

                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    if (! $product || ! $product->is_active) {
                        throw ValidationException::withMessages([
                            'items' => 'A selected product is no longer available.',
                        ]);
                    }
                    // Ownership: a sale can only include the active business's
                    // products. Blocks a cross-business product in the cart.
                    // Untagged (legacy) products are treated as belonging.
                    if (! $this->belongsToActiveBusiness($product->business_type)) {
                        throw ValidationException::withMessages([
                            'items' => "Product \"{$product->name}\" belongs to another business type.",
                        ]);
                    }
                    if (! empty($line['variant_id'])) {
                        $variant = $variants->get($line['variant_id']);
                        if (! $variant || (int) $variant->product_id !== (int) $product->id || ! $variant->is_active) {
                            throw ValidationException::withMessages([
                                'items' => "Variant for \"{$product->name}\" is no longer available.",
                            ]);
                        }
                        if ((float) $variant->stock_quantity < (float) $line['quantity']) {
                            throw ValidationException::withMessages([
                                'items' => "Insufficient stock for variant \"{$variant->name}\" (only {$variant->stock_quantity} left).",
                            ]);
                        }
                    }
                    $available = $product->availableAt($branchId);
                    if ($available < $this->linePricing($line, $product, $variants, $customer, $applyBakeryDiscount)['quantity']) {
                        throw ValidationException::withMessages([
                            'items' => "Insufficient stock for \"{$product->name}\" (only {$available} left).",
                        ]);
                    }
                    // Product-level expiry (medical / grocery / bakery): a product
                    // carrying its own expiry date that has passed is never sold.
                    // This is the aggregate-stock safety net; batch-tracked products
                    // are also protected per-lot in the deduction loop below.
                    if ($blockExpired && $product->expiry_date && $product->expiry_date->isBefore(now()->startOfDay())) {
                        throw ValidationException::withMessages([
                            'items' => "\"{$product->name}\" is expired and cannot be sold.",
                        ]);
                    }
                    // Pharmacy: a prescription-only medicine is never dispensed
                    // without a supplied prescription that includes it. (The full
                    // safety gate — verification, validity, pharmacist — ran above
                    // for the medical vertical; this line keeps the base rule for
                    // every other install where the prescription flag is set.)
                    if ($product->prescription_required) {
                        $covered = collect($prescriptionItems)->contains(
                            fn ($it) => (int) ($it['product_id'] ?? 0) === (int) $product->id
                        );
                        if (! $covered) {
                            throw ValidationException::withMessages([
                                'items' => "\"{$product->name}\" requires a prescription that includes it.",
                            ]);
                        }
                    }
                    // Wholesale minimum order quantity: a product configured with
                    // a min order cannot be sold below it while the feature is on
                    // (wholesale-only flag). A product-specific rule, not a
                    // customer rule — a bulk product is never split below its lot.
                    if ($applyMinOrder && (int) $product->min_order_qty > 0) {
                        $ordered = (float) ($line['quantity'] ?? 1);
                        if ($ordered < (float) $product->min_order_qty) {
                            throw ValidationException::withMessages([
                                'items' => "\"{$product->name}\" has a minimum order of {$product->min_order_qty} unit(s).",
                            ]);
                        }
                    }
                }

                // Resolve each line's menu modifiers (restaurant add-ons) and
                // add their extra prices to the subtotal. Validation ensures a
                // chosen option belongs to a group attached to the product and
                // that required-group / selection caps are respected.
                $lineModifiers = [];
                $subtotal = 0;
                foreach ($lines as $idx => $line) {
                    $product = $products->get($line['product_id']);
                    $resolved = $this->resolveLineModifiers($line, $product);
                    $lineModifiers[$idx] = $resolved;
                    $subtotal += $this->linePricing($line, $product, $variants, $customer, $applyBakeryDiscount)['line_total']
                        + collect($resolved)->sum('extra_price');
                }
                $subtotal = round($subtotal, 2);

                // Optional line-level discount off the subtotal (default 0 = unchanged).
                $discount = round((float) $request->input('discount', 0), 2);
                if ($discount > $subtotal) {
                    throw ValidationException::withMessages([
                        'discount' => 'Discount cannot exceed the subtotal.',
                    ]);
                }

                $customerId = $request->input('customer_id');

                // Loyalty points redeemed at checkout: 1 point = 1 currency unit
                // discount, applied IN ADDITION to the manual discount. Requires a
                // customer with a sufficient balance; validated here (inside the
                // transaction) and deducted later with an auditable ledger row.
                $redeemPoints = (int) $request->input('redeem_points', 0);
                $loyaltyDiscount = 0.0;
                $redeemCustomer = null;
                if ($redeemPoints > 0) {
                    if (! $customerId) {
                        throw ValidationException::withMessages([
                            'redeem_points' => 'A customer is required to redeem loyalty points.',
                        ]);
                    }
                    $redeemCustomer = Customer::find($customerId);
                    if (! $redeemCustomer) {
                        throw ValidationException::withMessages([
                            'redeem_points' => 'The selected customer no longer exists.',
                        ]);
                    }
                    if (! $this->belongsToActiveBusiness($redeemCustomer->business_type)) {
                        throw ValidationException::withMessages([
                            'redeem_points' => 'This customer belongs to another business type.',
                        ]);
                    }
                    if ((int) $redeemCustomer->loyalty_points < $redeemPoints) {
                        throw ValidationException::withMessages([
                            'redeem_points' => 'The customer has only '.$redeemCustomer->loyalty_points.' points.',
                        ]);
                    }
                    // Configurable minimum redemption (Retail loyalty rules): a
                    // customer must redeem at least N points per transaction when
                    // the rule is configured (default 0 = no minimum).
                    $minRedeem = (int) round((float) Setting::value('loyalty_min_redeem', 0));
                    if ($minRedeem > 0 && $redeemPoints < $minRedeem) {
                        throw ValidationException::withMessages([
                            'redeem_points' => "At least {$minRedeem} points must be redeemed per transaction.",
                        ]);
                    }
                    $loyaltyDiscount = round((float) $redeemPoints * (float) Setting::value('loyalty_redeem_rate', 1), 2);
                    if ($discount + $loyaltyDiscount > $subtotal) {
                        throw ValidationException::withMessages([
                            'redeem_points' => 'Discount plus redeemed points cannot exceed the subtotal.',
                        ]);
                    }
                }

                // Auto-apply the best in-force seasonal promotion per qualifying
                // line (Retail). Data-driven: only promotions for the product's
                // own business type fire, so other verticals are never affected.
                $promotionDiscount = 0.0;
                $promotionId = null;
                // Fetch the in-force promotions covering the cart's products and
                // categories ONCE, then match per line in memory — instead of one
                // promotions query per line (N lines → N queries).
                $promoPromotions = RetailController::promotionsFor(
                    $lines->map(fn ($l) => $products->get($l['product_id']))->filter()->unique('id')->values()
                );
                foreach ($lines as $line) {
                    $product = $products->get($line['product_id']);
                    $pricing = $this->linePricing($line, $product, $variants, $customer, $applyBakeryDiscount);
                    [$pDisc, $pId] = RetailController::linePromotion($product, $pricing['line_total'], (float) $pricing['quantity'], $promoPromotions);
                    if ($pDisc > 0) {
                        $promotionDiscount += $pDisc;
                        $promotionId ??= $pId;
                    }
                }
                $promotionDiscount = round($promotionDiscount, 2);

                $taxable = round($subtotal - $discount - $loyaltyDiscount - $promotionDiscount, 2);
                $taxRate = Setting::taxRate();
                $tax = round($taxable * $taxRate, 2);

                // Restaurant: a configurable service charge (%) on the taxable
                // amount plus an optional flat delivery charge are added on top
                // of tax. Both default to 0 so non-restaurant sales are unchanged.
                // The service_charge_enabled business option gates the charge: when
                // off, the charge is forced to 0 no matter what the client sends.
                // When on, the configured default rate applies unless the order
                // supplies its own.
                $serviceChargeEnabled = \App\Support\BusinessType::activeFlagEnabled('service_charge_enabled');
                $defaultServiceChargeRate = (float) \App\Models\Setting::value('service_charge_rate');
                $serviceChargeRate = $serviceChargeEnabled
                    ? min(max((float) $request->input('service_charge_rate', $defaultServiceChargeRate), 0), 100)
                    : 0;
                $serviceCharge = round($taxable * $serviceChargeRate / 100, 2);
                $deliveryCharge = round((float) $request->input('delivery_charge', 0), 2);

                    // Restaurant: deals/combos sold on the order. Each deal must be
                    // active and within its validity window; its bundled price is
                    // charged on top of the items.
                    $dealCharge = 0.0;
                    $resolvedDeals = [];
                    $dealLines = $request->input('deals');
                    if (! empty($dealLines) && is_array($dealLines)) {
                        $deals = \App\Models\Deal::whereIn('id', collect($dealLines)->pluck('deal_id'))
                            ->where(\App\Models\Setting::activeBusinessScope())
                            ->get()
                            ->keyBy('id');
                        foreach ($dealLines as $d) {
                            $deal = $deals->get($d['deal_id']);
                            if (! $deal || ! $deal->isCurrentlyValid()) {
                                throw ValidationException::withMessages([
                                    'deals' => 'A selected deal is no longer available.',
                                ]);
                            }
                            $qty = (float) ($d['quantity'] ?? 1);
                            $dealCharge += round((float) $deal->price * $qty, 2);
                            $resolvedDeals[] = ['deal' => $deal, 'qty' => $qty];
                        }
                    }

                    // Grocery bundles: fixed-price packs whose component products
                    // are deducted from stock at sale time.
                    $bundleCharge = 0.0;
                    $resolvedBundles = [];
                    $bundleLines = $request->input('bundles');
                    if (! empty($bundleLines) && is_array($bundleLines)) {
                        $bundles = \App\Models\GroceryBundle::with('items.product')
                            ->whereIn('id', collect($bundleLines)->pluck('bundle_id'))
                            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
                            ->get()
                            ->keyBy('id');
                        foreach ($bundleLines as $b) {
                            $bundle = $bundles->get($b['bundle_id']);
                            if (! $bundle || ! $bundle->is_active) {
                                throw ValidationException::withMessages(['bundles' => 'A selected grocery bundle is no longer available.']);
                            }
                            $qty = (float) ($b['quantity'] ?? 1);
                            $bundleCharge += round((float) $bundle->price * $qty, 2);
                            $resolvedBundles[] = ['bundle' => $bundle, 'qty' => $qty];
                        }
                    }
                    $dealCharge = round($dealCharge + $bundleCharge, 2);

                $total = round($taxable + $tax + $serviceCharge + $deliveryCharge + $dealCharge, 2);

                $method = $request->input('payment_method', 'card');

                $paidAmount = $total;
                $creditAmount = 0;

                // `room` = a hotel guest's restaurant order charged to their folio.
                // Like credit, no till cash is collected; the hotel collects the
                // amount at folio settlement. No customer is required — the room
                // (via the reservation) is the payer, linked later by the
                // hotel-folio charge-to-room endpoint.
                if (in_array($method, ['credit', 'room'], true)) {
                    $paidAmount = 0;
                    $creditAmount = $total;
                } elseif ($method === 'partial') {
                    $paidAmount = (float) $request->input('paid_amount', 0);
                    $creditAmount = round($total - $paidAmount, 2);
                    if ($paidAmount <= 0 || $paidAmount >= $total) {
                        throw ValidationException::withMessages([
                            'paid_amount' => 'Partial payment must be greater than 0 and less than the total.',
                        ]);
                    }
                }

                if ($creditAmount > 0 && ! $customerId && $method !== 'room') {
                    throw ValidationException::withMessages([
                        'customer_id' => 'A customer is required for credit or partial payment.',
                    ]);
                }

                $register = CashRegister::where('user_id', $request->user()->id)
                    ->where('status', 'open')
                    ->latest('id')
                    ->first();

                // Snapshot the display currency + the exchange rate in force at
                // the moment of sale so the receipt/report can reproduce what the
                // cashier saw. When the display currency has no configured rate it
                // is rendered as the base currency (formatMoney fallback), so the
                // snapshot records the base at 1:1 — the stored amount is genuinely
                // base and must never be mislabelled as a foreign currency.
                $snapCurrency = CurrencyService::code();
                $snapRate = CurrencyService::rate($snapCurrency);
                if ($snapRate === null) {
                    $snapCurrency = CurrencyService::baseCurrency();
                    $snapRate = 1.0;
                }

                $orderType = $request->input('order_type', 'dine_in');
                if ($orderType === 'delivery' && empty($request->input('delivery_address'))) {
                    throw ValidationException::withMessages([
                        'delivery_address' => 'A delivery address is required for delivery orders.',
                    ]);
                }

                $order = PosOrder::create([
                    'order_number' => $orderNumber,
                    'client_ref' => $clientRef,
                    'user_id' => $request->user()->id,
                    'pharmacist_id' => $isPharmacy ? ($request->input('pharmacist_id') ?: ($pharmacy::userIsPharmacist($request->user()) ? $request->user()->id : null)) : null,
                    'prescription_id' => $prescription?->id,
                    'customer_id' => $customerId,
                    'cash_register_id' => $register?->id,
                    'branch_id' => $request->user()->branch_id,
                    ...(\App\Models\Setting::tableHasColumn('pos_orders', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'discount_amount' => $discount,
                    'promotion_discount' => $promotionDiscount,
                    'promotion_id' => $promotionId,
                    'loyalty_points_used' => $redeemPoints,
                    'loyalty_discount' => $loyaltyDiscount,
                    'total' => $total,
                    'paid_amount' => $paidAmount,
                    'credit_amount' => $creditAmount,
                    'payment_method' => $method,
                    'currency' => $snapCurrency,
                    'exchange_rate' => $snapRate,
                    'status' => 'paid',
                    // Restaurant vertical
                    'order_type' => $orderType,
                    'restaurant_table_id' => $request->input('restaurant_table_id'),
                    'waiter_id' => $request->input('waiter_id'),
                    'guests_count' => $request->input('guests_count'),
                    'service_charge' => $serviceCharge,
                    'service_charge_rate' => $serviceChargeRate,
                    'delivery_charge' => $deliveryCharge,
                    'deal_charge' => $dealCharge,
                    'delivery_address' => $request->input('delivery_address'),
                    'delivery_phone' => $request->input('delivery_phone'),
                    'delivery_customer_name' => $request->input('delivery_customer_name'),
                    'delivery_source' => $request->input('delivery_source'),
                    'delivery_note' => $request->input('delivery_note'),
                ]);

                // Loyalty: deduct redeemed points (ledger row) and accrue points
                // on the charged total. Both inside the sale transaction.
                if ($redeemPoints > 0 && $redeemCustomer) {
                    $redeemCustomer->redeemLoyalty(
                        $redeemPoints,
                        $order->order_number,
                        'Redeemed on '.$order->order_number,
                        $request->user()->id
                    );
                }
                if ($customerId && $total > 0) {
                    $customer = Customer::find($customerId);
                    if ($customer) {
                        if (! $this->belongsToActiveBusiness($customer->business_type)) {
                            throw ValidationException::withMessages([
                                'customer_id' => 'This customer belongs to another business type.',
                            ]);
                        }
                        $customer->accrueLoyalty(
                            (float) $total,
                            $order->order_number,
                            'Sale '.$order->order_number,
                            $request->user()->id
                        );
                    }
                }

                // Pharmacy: the batch each sold line drew from, captured during the
                // stock loop so the controlled-drug register can name the exact lot.
                $batchByItem = [];
                $conversion = app(\App\Services\UnitConversionService::class);
                $fefo = app(\App\Services\Grocery\FefoBatchService::class);

                foreach ($lines as $idx => $line) {
                    $product = $products->get($line['product_id']);
                    // Resolve the effective unit price + base-unit quantity. For a
                    // weighable/loose line the base is kg; for a multi-unit line the
                    // base is the product's BASE unit (quantity × conversion).
                    // line_total always equals unit_price × quantity (base units).
                    $pricing = $this->linePricing($line, $product, $variants, $customer, $applyBakeryDiscount);
                    $baseQty = round((float) $pricing['quantity'], 3);
                    $item = PosOrderItem::create([
                        'pos_order_id' => $order->id,
                        'product_id' => $product->id,
                        'variant_id' => ! empty($line['variant_id']) ? (int) $line['variant_id'] : null,
                        'variant_name' => ! empty($line['variant_id']) && ($variants->get($line['variant_id']) ?? null)
                            ? $variants->get($line['variant_id'])->name
                            : null,
                        'product_name' => $product->name,
                        'unit_price' => $pricing['unit_price'],
                        'quantity' => $baseQty,
                        'line_total' => $pricing['line_total'],
                        'weight_kg' => $pricing['weight_kg'],
                        'weight_value' => $pricing['weight_value'] ?? null,
                        'weight_unit' => $pricing['weight_unit'] ?? null,
                        'product_unit_id' => $pricing['product_unit_id'],
                        'unit_quantity' => $pricing['unit_quantity'],
                    ]);

                    // Restaurant: record the add-ons chosen on this line (snapshot
                    // of group/option name + extra price so history stays correct).
                    foreach ($lineModifiers[$idx] ?? [] as $mod) {
                        PosOrderItemModifier::create([
                            'pos_order_item_id' => $item->id,
                            'modifier_group_id' => $mod['group_id'],
                            'modifier_option_id' => $mod['option_id'],
                            'group_name' => $mod['group_name'],
                            'option_name' => $mod['option_name'],
                            'extra_price' => $mod['extra_price'],
                            'quantity' => $mod['quantity'],
                        ]);
                    }
                    // A variant sale decrements the variant's own stock AND the
                    // product's aggregate pool (which stays the sum of its
                    // variants + any non-variant stock).
                    if (! empty($line['variant_id'])) {
                        $variant = $variants->get($line['variant_id']);
                        $variant->stock_quantity = round(max(0, (float) $variant->stock_quantity - (float) $line['quantity']), 3);
                        $variant->save();
                    }
                    // Non-inventory services (per-head packages/menus, staff,
                    // consultation, ...) never consume stock: skip the decrement
                    // so a service can be sold in any quantity and never goes
                    // negative.
                    if ($product->tracksStock()) {
                        $product->adjustStock(-$baseQty, 'sale', 'Sale '.$order->order_number, $request->user()->id, $branchId);
                    }

                    // Batch-tracked products: decrement lots FEFO (oldest expiry
                    // first). Only NON-EXPIRED batches are in the pool, so if the
                    // required quantity cannot be met from them the sale is
                    // refused — an expired batch is never sold (the transaction
                    // rolls back, including the aggregate stock decrement above).
                    // A product with ANY batch rows is managed strictly by lot,
                    // so even an all-expired pool (empty non-expired subset)
                    // refuses the sale instead of falling back to aggregate stock.
                    $batchUsed = null;
                    if ($batchTrackedProductIds->contains((int) $product->id)) {
                        $allocations = $fefo->consume($product, (float) $baseQty, $batches[$product->id] ?? collect());
                        $fefo->recordAllocations($item, $allocations);
                        $batchUsed = $allocations[0]['batch_id'] ?? null;
                    }
                    // Remember the batch this line drew from — on the controlled
                    // drug register (exact-lot audit trail) AND on the order line.
                    $batchByItem[$item->id] = $batchUsed;

                    // Serial-tracked products: mark the named serials as sold.
                    if (! empty($line['serial_numbers'])) {
                        foreach ($line['serial_numbers'] as $sn) {
                            $serial = ProductSerial::where('serial_number', (string) $sn)
                                ->where('product_id', $product->id)
                                ->where('status', ProductSerial::IN_STOCK)
                                ->first();
                            if ($serial) {
                                $serial->update([
                                    'status' => ProductSerial::SOLD,
                                    'pos_order_item_id' => $item->id,
                                    'customer_id' => $order->customer_id,
                                    'final_status' => 'sold',
                                ]);
                                app(\App\Services\Electronics\DeviceLifecycleService::class)->record(
                                    $serial,
                                    'sold',
                                    'Sold on order '.$order->order_number,
                                    ['order_id' => $order->id, 'order_number' => $order->order_number, 'customer_id' => $order->customer_id],
                                    $request->user()?->id
                                );
                            }
                        }
                    }
                }

                // ---- Pharmacy: controlled-drug register + prescription link ----
                // If the sale includes a controlled/narcotic medicine, the patient
                // + prescriber identity MUST be captured and each controlled line is
                // written to the register (a printable audit trail). The whole sale
                // aborts (rolls back) when the identity is missing.
                $controlledLines = $order->items()->whereHas('product', fn ($q) => $q->where('is_controlled', true))->get();
                if ($controlledLines->isNotEmpty()) {
                    $patientName = trim((string) $request->input('patient_name', ''));
                    $doctorName = trim((string) $request->input('doctor_name', ''));
                    if ($patientName === '') {
                        throw ValidationException::withMessages([
                            'patient_name' => 'The patient name is required for a controlled / narcotic drug.',
                        ]);
                    }
                    if ($doctorName === '') {
                        throw ValidationException::withMessages([
                            'doctor_name' => 'The prescribing doctor name is required for a controlled / narcotic drug.',
                        ]);
                    }
                    // A controlled drug is only dispensed against a prescription
                    // that includes it. The medical guard above enforced this for
                    // the pharmacy vertical; keep the hard check here too so the
                    // register never records a controlled line without a valid Rx.
                    if ($isPharmacy && ! $prescription) {
                        throw ValidationException::withMessages([
                            'prescription_id' => 'A prescription is required for a controlled / narcotic drug.',
                        ]);
                    }

                    $pharmacistId = $isPharmacy ? ($request->input('pharmacist_id') ?: null) : null;
                    $batchById = $batchByItem;

                    foreach ($controlledLines as $cline) {
                        $batchRow = $batchById[$cline->id] ?? null
                            ? ProductBatch::find($batchById[$cline->id])
                            : null;
                        \App\Models\ControlledDrugEntry::create([
                            'pos_order_id' => $order->id,
                            'product_id' => $cline->product_id,
                            'product_batch_id' => $batchById[$cline->id] ?? null,
                            'batch_number' => $batchRow?->batch_number,
                            'prescription_id' => $prescription?->id,
                            'prescription_no' => $prescription?->id ? 'RX-'.$prescription->id : null,
                            'patient_name' => $patientName,
                            'patient_phone' => $request->input('patient_phone') ?: null,
                            'patient_age' => $request->input('patient_age') ? (int) $request->input('patient_age') : null,
                            'patient_id_no' => $request->input('patient_id_no') ?: null,
                            'doctor_name' => $doctorName,
                            'quantity' => (float) $cline->quantity,
                            'unit_price' => (float) $cline->unit_price,
                            'line_total' => (float) $cline->line_total,
                            'dispensed_at' => now(),
                            'created_by' => $request->user()->id,
                            'pharmacist_id' => $pharmacistId,
                        ]);
                    }
                }

                // Link the dispensed prescription to this sale so the history is
                // searchable and the dispensed quantities are auditable. (A
                // prescription is inherently scoped to the active business — its
                // items were validated against it at creation and re-validated
                // above, so a foreign prescription is never linked.)
                if ($prescription) {
                    $isRepeat = $prescription->pos_order_id && $prescription->canRepeat();
                    $updates = [
                        'pos_order_id' => $order->id,
                        'status' => 'dispensed',
                    ];
                    // Authorised repeat-refill workflow: a repeat consumes one
                    // refill unit; the first dispense does not.
                    if ($isRepeat) {
                        $updates['refills_used'] = min((int) $prescription->refills_authorized, (int) $prescription->refills_used + 1);
                    }
                    $prescription->update($updates);
                }

                // Restaurant: record the deals sold on this order, seat the
                // party at its table, apply recipe food costs (deducting the
                // ingredients) and print the Kitchen Order Ticket. All inside
                // the sale transaction so a failure rolls the whole sale back.
                foreach ($resolvedDeals as $rd) {
                    PosOrderDeal::create([
                        'pos_order_id' => $order->id,
                        'deal_id' => $rd['deal']->id,
                        'name' => $rd['deal']->name,
                        'price' => $rd['deal']->price,
                        'quantity' => $rd['qty'],
                    ]);
                }

                // Grocery bundles: deduct each component product from stock
                // (FEFO when batch-tracked). Runs inside the sale transaction so
                // an insufficient component rolls the whole sale back.
                foreach ($resolvedBundles as $rb) {
                    $bundleQty = (float) $rb['qty'];
                    foreach ($rb['bundle']->items as $bi) {
                        $component = Product::lockForUpdate()->find($bi->product_id);
                        if (! $component || ! $component->tracksStock()) {
                            continue;
                        }
                        $needed = round((float) $bi->quantity * $bundleQty, 3);
                        $component->adjustStock(-$needed, 'sale', 'Bundle '.$rb['bundle']->name.' on '.$order->order_number, $request->user()->id, $branchId);

                        $componentBatchTracked = ProductBatch::where('product_id', $component->id)
                            ->where('quantity', '>', 0)
                            ->exists();
                        if ($componentBatchTracked) {
                            $pool = app(\App\Services\Grocery\FefoBatchService::class)->sellablePool([$component->id]);
                            app(\App\Services\Grocery\FefoBatchService::class)->consume($component, $needed, $pool[$component->id] ?? collect());
                        }
                    }
                }

                $isRestaurant = Setting::activeBusinessType() === \App\Support\BusinessType::RESTAURANT;
                if ($isRestaurant) {
                    $restaurant = app(RestaurantService::class);

                    $tableId = $request->input('restaurant_table_id');
                    if ($tableId) {
                        $table = RestaurantTable::find($tableId);
                        if ($table) {
                            // A table that already has an UNPAID (pending) order is
                            // still in use by a party that has not paid — a second
                            // dine-in sale would bill the same table twice.
                            $unsettled = $table->activeOrders()->where('status', 'pending')
                                ->where('id', '!=', $order->id)->exists();
                            if ($unsettled) {
                                throw ValidationException::withMessages([
                                    'restaurant_table_id' => 'Table "'.$table->name.'" already has an open (unpaid) order. Settle it before billing this table again.',
                                ]);
                            }
                            $restaurant->seatOrderAtTable($order, $table);
                        }
                    }

                    $restaurant->applyRecipeCostsAndDeduct($order, $request->user()->id, $branchId);

                    // A KOT is printed for every restaurant order unless the
                    // auto_send_kot option is off (then the cashier presses the
                    // POS "Send to Kitchen" button instead).
                    if ((bool) Setting::value('auto_send_kot', true)) {
                        $stationId = $request->input('kitchen_station_id');
                        $restaurant->generateKots($order, $stationId ? (int) $stationId : null, $request->user()->id);
                    }
                }

                // Split / multi-method tender (optional). When supplied, the
                // tender lines become authoritative: they update the order's
                // paid/credit allocation and dominant method, and the customer
                // charge + ledger below use those recomputed values.
                $paymentLines = $request->input('payments');
                $split = is_array($paymentLines) && count($paymentLines) > 0;

                if ($split) {
                    app(PaymentService::class)->recordForOrder($order, $paymentLines, $register?->id, $request->user()->id);
                    $paidAmount = (float) $order->paid_amount;
                    $creditAmount = (float) $order->credit_amount;
                    $method = $order->payment_method;
                }

                if ($creditAmount > 0 && $customerId) {
                    $customer = Customer::find($customerId);

                    if (! $customer || ! $this->belongsToActiveBusiness($customer->business_type)) {
                        throw ValidationException::withMessages([
                            'customer_id' => 'This customer belongs to another business type.',
                        ]);
                    }

                    // Credit-limit gate: block a credit sale that would push the
                    // customer over their limit unless an admin explicitly
                    // overrides (audited as a permissioned action). A customer
                    // on credit hold is blocked regardless of remaining limit.
                    $limit = $customer->effectiveCreditLimit();
                    $isOverride = (bool) $request->boolean('ignore_credit_limit');
                    $holdOverride = (bool) $request->boolean('ignore_credit_hold');
                    if ($customer->credit_hold && ! $isOverride && ! $holdOverride) {
                        throw ValidationException::withMessages([
                            'customer_id' => 'This customer is on credit hold. An admin override is required to continue.',
                        ]);
                    }
                    if ($customer->credit_hold && ($isOverride || $holdOverride)) {
                        app(AuditService::class)->log('wholesale.credit_hold.overridden', $request->user()->id, [
                            'customer_id' => $customer->id,
                            'order_number' => $order->order_number,
                            'credit_amount' => $creditAmount,
                        ], 'Credit hold override used on sale', Customer::class, $customer->id);
                    }
                    $wouldExceed = $limit !== null && ((float) $customer->balance + $creditAmount) > $limit;
                    if ($wouldExceed && ! $isOverride) {
                        throw ValidationException::withMessages([
                            'customer_id' => 'This customer is over their credit limit ('.number_format($limit, 2).'). An admin override is required to continue.',
                        ]);
                    }
                    if ($wouldExceed && $isOverride) {
                        app(AuditService::class)->log('wholesale.credit_limit.overridden', $request->user()->id, [
                            'customer_id' => $customer->id,
                            'order_number' => $order->order_number,
                            'credit_amount' => $creditAmount,
                            'credit_limit' => $limit,
                        ], 'Credit limit override used on sale', Customer::class, $customer->id);
                    }

                    $customer->charge($creditAmount, $order->order_number, 'Credit sale '.$order->order_number, $request->user()->id);
                }

                // Wholesale distributor commission: record a commission ledger
                // row for the customer's salesman (idempotent per order).
                if ($customerId && \App\Models\Setting::activeBusinessType() === \App\Support\BusinessType::WHOLESALE) {
                    app(\App\Services\Wholesale\WholesaleCommissionService::class)
                        ->recordForOrder($order, $customer, $request->user()->id);
                }

                // Garments sales commission: record staff commission per sale
                // line from the active commission rules (idempotent per order).
                if (\App\Models\Setting::activeBusinessType() === \App\Support\BusinessType::GARMENTS) {
                    app(\App\Services\GarmentCommissionService::class)
                        ->recordForOrder($order, $request->user()->id);
                }

                if ($split) {
                    $this->postSplitSaleToLedger($order, $request->user());
                } else {
                    $this->postSaleToLedger($order, $method, $total, $paidAmount, $creditAmount, $request->user());
                }

                // Restaurant dine-in: closing the bill releases the table (an
                // optional cleaning step when enabled). A table with another
                // unpaid order is never released.
                if ($isRestaurant && $order->order_type === 'dine_in' && $order->restaurant_table_id) {
                    $table = RestaurantTable::find($order->restaurant_table_id);
                    if ($table) {
                        app(RestaurantService::class)->settleAndReleaseTable($table);
                    }
                }

                return $order;
            });
    }

    /**
     * Validate and resolve the menu modifiers chosen on a sale line.
     *
     * Each selected option must belong to a modifier group attached to the
     * product, and the group's selection rules (required, min/max) must hold.
     * Returns the resolved modifier snapshots (with extra price × quantity)
     * that are stored on the order line.
     *
     * @return array<int, array{group_id:int,option_id:int,group_name:string,option_name:string,extra_price:float,quantity:float}>
     */
    private function resolveLineModifiers(array $line, Product $product): array
    {
        $product->loadMissing('modifierGroups.options');

        // No groups attached to the product -> nothing to validate.
        if ($product->modifierGroups->isEmpty()) {
            return [];
        }

        $selected = $line['modifiers'] ?? [];
        $optionIds = collect($selected)->pluck('option_id')->filter()->unique();
        $options = $optionIds->isNotEmpty()
            ? ModifierOption::with('group')->whereIn('id', $optionIds)->get()->keyBy('id')
            : collect();

        $resolved = [];
        $groupCounts = [];

        foreach ($selected as $sel) {
            $option = $options->get($sel['option_id'] ?? null);
            if (! $option || ! $option->is_active || ! $option->group || ! $option->group->is_active) {
                throw ValidationException::withMessages([
                    'items' => 'A selected modifier is no longer available.',
                ]);
            }
            if (! $product->modifierGroups->contains('id', $option->modifier_group_id)) {
                throw ValidationException::withMessages([
                    'items' => "Modifier \"{$option->name}\" is not available for \"{$product->name}\".",
                ]);
            }

            $qty = (float) ($sel['quantity'] ?? 1);
            $groupCounts[$option->modifier_group_id] = ($groupCounts[$option->modifier_group_id] ?? 0) + 1;
            $resolved[] = [
                'group_id' => $option->modifier_group_id,
                'option_id' => $option->id,
                'group_name' => $option->group->name,
                'option_name' => $option->name,
                'extra_price' => round((float) $option->extra_price * $qty, 2),
                'quantity' => $qty,
            ];
        }

        foreach ($product->modifierGroups as $group) {
            $count = $groupCounts[$group->id] ?? 0;
            $min = $group->is_required ? max(1, (int) $group->min_selections) : (int) $group->min_selections;
            if ($count < $min) {
                throw ValidationException::withMessages([
                    'items' => "Select at least one option for \"{$group->name}\".",
                ]);
            }
            if ($group->max_selections !== null && $count > (int) $group->max_selections) {
                throw ValidationException::withMessages([
                    'items' => "Select at most {$group->max_selections} option(s) for \"{$group->name}\".",
                ]);
            }
        }

        return $resolved;
    }

    /**
     * Resolve the effective unit price and base-unit quantity for a sale line.
     *
     * Three line shapes are supported (all optional, so existing callers are
     * unaffected):
     *   - `weight` (kg)  → a loose/weighable sale. Base = kg; unit_price is the
     *     product's selling_price interpreted as PRICE PER KG; line_total =
     *     price_per_kg × weight.
     *   - `product_unit_id` → a multi-unit sale. The chosen ProductUnit's price
     *     (or base price × conversion) is used; base quantity = quantity ×
     *     conversion_factor; line_total = unit_price × quantity.
     *   - neither → the existing behaviour: variant price override or the
     *     product's selling_price, base = quantity.
     *
     * The invariant line_total === unit_price × quantity (base units) always
     * holds, so existing stock/report math stays valid.
     *
     * @return array{unit_price:float,quantity:float,line_total:float,weight_kg:?float,product_unit_id:?int,unit_quantity:?float}
     */
    private function linePricing(array $line, Product $product, $variants = null, ?Customer $customer = null, bool $applyBakeryDiscount = false): array
    {
        // The base price is the customer's price level (Retail/Wholesale/Dealer)
        // when one is billed, otherwise the product's selling price. In the
        // wholesale vertical the pricing engine also resolves quantity tiers,
        // customer price lists and bulk discounts from the line quantity.
        $pricingQty = (float) ($line['weight'] ?? $line['weight_value'] ?? $line['quantity'] ?? 1);
        $basePrice = $customer ? $customer->priceFor($product, max(0.0, $pricingQty)) : (float) $product->selling_price;

        // Product-level discount (Retail): a product configured with a
        // discount_percent is billed at its discounted price. Gated by the
        // retail-only `discounts_enabled` flag (the flag exists only for the
        // retail vertical, so other verticals are unaffected).
        // Grocery product-level discounts are part of the grocery catalog; retail
        // keeps its explicit discounts_enabled flag. Other verticals unaffected.
        if ((\App\Support\BusinessType::activeFlagEnabled('discounts_enabled')
                || \App\Models\Setting::activeBusinessType() === \App\Support\BusinessType::GROCERY)
            && (float) $product->discount_percent > 0) {
            $basePrice = round($basePrice * (1 - min((float) $product->discount_percent, 100) / 100), 2);
        }

        // Bakery end-of-day discount rules: apply the in-force same-day rule to
        // the base unit price so a bakery sale bills the discounted end-of-day
        // price. Gated by the `discount_rules` module (bakery-unique) so no
        // other vertical is affected; the discount feeds the price-per-kg /
        // multi-unit / variant price alike. A product-specific rule wins over
        // the catch-all (see BakeryService::ruleFor).
        if ($applyBakeryDiscount) {
            $rule = app(\App\Services\BakeryService::class)->ruleFor($product);
            if ($rule) {
                $basePrice = round($basePrice * (1 - (float) $rule->discount_percent / 100), 2);
            }
        }

        $unitConversion = app(\App\Services\UnitConversionService::class);
        $productBaseUnit = $unitConversion->unitKeyFromProduct($product);

        // 1. Loose / weighable sale — weight takes priority. Weight may be given
        // in kg (default), g, L or ml; everything is normalised to the product's
        // base unit before stock is deducted.
        $rawWeight = $line['weight'] ?? $line['weight_value'] ?? null;
        if ($rawWeight !== null && (float) $rawWeight > 0) {
            $weightValue = (float) $rawWeight;
            $weightUnit = $unitConversion->normalizeKey($line['weight_unit'] ?? 'kg') ?: 'kg';
            $weightInBase = $weightUnit === $productBaseUnit
                ? $weightValue
                : $unitConversion->convert($weightValue, $weightUnit, $productBaseUnit);
            $pricePerBase = $basePrice;
            $fixedPrice = isset($line['fixed_price']) && (float) $line['fixed_price'] > 0
                ? (float) $line['fixed_price']
                : null;
            $lineTotal = $fixedPrice ?? round($pricePerBase * $weightInBase, 2);

            return [
                'unit_price' => $fixedPrice !== null && $weightInBase > 0
                    ? round($fixedPrice / $weightInBase, 2)
                    : $pricePerBase,
                'quantity' => round($weightInBase, 3),
                'line_total' => round($lineTotal, 2),
                'weight_kg' => $productBaseUnit === 'kg'
                    ? round($weightInBase, 3)
                    : round($unitConversion->convert($weightInBase, $productBaseUnit, 'kg'), 3),
                'weight_value' => round($weightValue, 3),
                'weight_unit' => $weightUnit,
                'product_unit_id' => null,
                'unit_quantity' => null,
            ];
        }

        // 2. Multi-unit sale — a chosen ProductUnit on the product.
        if (! empty($line['product_unit_id'])) {
            $pu = $product->productUnits->firstWhere('id', (int) $line['product_unit_id']);
            if ($pu) {
                $pu->loadMissing('unit');
                $qty = (float) ($line['quantity'] ?? 1);
                $unitKey = $unitConversion->normalizeKey($pu->unit?->symbol ?: $pu->unit?->name) ?: $productBaseUnit;
                $storedFactor = (float) $pu->conversion_factor;
                $factor = $storedFactor > 0 ? $storedFactor : 1.0;

                // Standard mass/volume units are authoritative from the unit
                // engine (1 g = 0.001 kg, 1 ml = 0.001 L). Custom count packaging
                // (dozen / box / carton) keeps its explicit conversion_factor.
                if ($unitKey !== $productBaseUnit
                    && $unitConversion->factor($unitKey)['dimension'] === $unitConversion->factor($productBaseUnit)['dimension']
                    && in_array($unitConversion->factor($unitKey)['dimension'], ['mass', 'volume'], true)) {
                    $factor = $unitConversion->factorRatio($unitKey, $productBaseUnit);
                } elseif ($storedFactor <= 0) {
                    try {
                        $factor = $unitConversion->factorRatio($unitKey, $productBaseUnit);
                    } catch (\Throwable) {
                        $factor = 1.0;
                    }
                }

                $unitPrice = $pu->price !== null && $pu->price !== ''
                    ? (float) $pu->price
                    : $basePrice * $factor;
                $perBase = $factor > 0 ? $unitPrice / $factor : $unitPrice;

                return [
                    'unit_price' => $perBase,
                    'quantity' => round($qty * $factor, 3),
                    'line_total' => round($unitPrice * $qty, 2),
                    'weight_kg' => null,
                    'weight_value' => null,
                    'weight_unit' => null,
                    'product_unit_id' => $pu->id,
                    'unit_quantity' => $qty,
                ];
            }
        }

        // 3. Plain / variant line — existing behaviour (variant override wins).
        $unitPrice = $basePrice;
        if (! empty($line['variant_id']) && $variants) {
            $variant = $variants->get($line['variant_id']);
            if ($variant && $variant->price !== null) {
                $unitPrice = (float) $variant->price;
            }
            // Garments markdowns: a variant's own discount (or, when the variant
            // has no override, the product's discount) reduces the billed unit
            // price. Gated by the discounts_enabled flag so other verticals are
            // unaffected.
            if ($variant && \App\Support\BusinessType::activeFlagEnabled('discounts_enabled')) {
                $variantDiscount = (float) ($variant->discount_percent ?? 0);
                if ($variantDiscount > 0) {
                    $unitPrice = round($unitPrice * (1 - min($variantDiscount, 100) / 100), 2);
                } elseif ((float) $product->discount_percent > 0) {
                    $unitPrice = round($unitPrice * (1 - min((float) $product->discount_percent, 100) / 100), 2);
                }
            }
        }
        $qty = (float) ($line['quantity'] ?? 1);

        return [
            'unit_price' => $unitPrice,
            'quantity' => $qty,
            'line_total' => round($unitPrice * $qty, 2),
            'weight_kg' => null,
            'weight_value' => null,
            'weight_unit' => null,
            'product_unit_id' => null,
            'unit_quantity' => null,
        ];
    }

    /**
     * Post a sale to the double-entry ledger (balanced debits/credits).
     *
     * A paid tender settles into CASH or BANK depending on the method's
     * `is_cash` flag (a mobile-wallet / bank-transfer / easypaisa / jazzcash
     * sale is BANK, not the till); an unpaid (credit/room/partial) balance
     * settles into AR.
     */
    private function postSaleToLedger($order, string $method, float $total, float $paidAmount, float $creditAmount, $user): void
    {
        $date = now()->toDateString();
        $desc = 'Sale '.$order->order_number;
        $paidAccount = $this->tenderAccount($method);

        if ($paidAmount > 0) {
            AccountService::post($paidAccount, 'debit', $paidAmount, $date, $desc, $order->order_number, $user->id);
        }
        if ($creditAmount > 0) {
            AccountService::post('AR', 'debit', $creditAmount, $date, $desc, $order->order_number, $user->id);
        }

        AccountService::post('SALES', 'credit', $total, $date, $desc, $order->order_number, $user->id);
    }

    /**
     * Post a split-tender sale to the ledger: one debit per method bucket (cash
     * → CASH, card/mobile/transfer → BANK, credit → AR) and a single SALES
     * credit. Keeps the double-entry balanced for multi-method sales.
     */
    private function postSplitSaleToLedger($order, $user): void
    {
        $date = now()->toDateString();
        $desc = 'Sale '.$order->order_number;

        foreach ($order->payments()->with('paymentMethod')->get() as $payment) {
            if ($payment->status !== 'paid') {
                continue;
            }
            $net = round((float) $payment->amount - (float) $payment->change_amount, 2);
            if ($net <= 0) {
                continue;
            }
            $method = $payment->paymentMethod;
            $account = $method?->is_cash ? 'CASH' : ($method?->code === 'credit' ? 'AR' : 'BANK');
            AccountService::post($account, 'debit', $net, $date, $desc, $order->order_number, $user->id);
        }

        AccountService::post('SALES', 'credit', (float) $order->total, $date, $desc, $order->order_number, $user->id);
    }

    /**
     * Reverse a sale's ledger postings (used on refund).
     */
    private function reverseSaleLedger($order, string $method, float $total, float $paidAmount, float $creditAmount, $user): void
    {
        $date = now()->toDateString();
        $desc = 'Refund '.$order->order_number;
        $ref = 'REV-'.$order->order_number;
        $paidAccount = $this->tenderAccount($method);

        if ($paidAmount > 0) {
            AccountService::post($paidAccount, 'credit', $paidAmount, $date, $desc, $ref, $user->id);
        }
        if ($creditAmount > 0) {
            AccountService::post('AR', 'credit', $creditAmount, $date, $desc, $ref, $user->id);
        }

        AccountService::post('SALES', 'debit', $total, $date, $desc, $ref, $user->id);
    }

    /**
     * The ledger account a paid tender settles into: CASH when the method is
     * cash (or a PaymentMethod flagged is_cash), otherwise BANK (card, mobile
     * wallet, easypaisa, jazzcash, bank transfer). Falls back to BANK for an
     * unknown code so a wallet/transfer sale is never misattributed to the till.
     */
    private function tenderAccount(string $method): string
    {
        if ($method === 'cash') {
            return 'CASH';
        }
        $pm = \App\Models\PaymentMethod::where('code', $method)->first();

        return ($pm && (bool) $pm->is_cash) ? 'CASH' : 'BANK';
    }

    /**
     * Reverse a split/multi-method sale's ledger postings (used on refund): one
     * credit per method bucket (cash → CASH, card/mobile/transfer → BANK,
     * credit → AR) and a single SALES debit. Mirrors postSplitSaleToLedger so a
     * split-tender refund is balanced and attributed to the same accounts the
     * sale used — never lumped onto the dominant method.
     */
    private function reverseSplitSaleLedger($order, $user): void
    {
        $date = now()->toDateString();
        $desc = 'Refund '.$order->order_number;
        $ref = 'REV-'.$order->order_number;

        foreach ($order->payments()->with('paymentMethod')->get() as $payment) {
            if ($payment->status !== 'paid') {
                continue;
            }
            $net = round((float) $payment->amount - (float) $payment->change_amount, 2);
            if ($net <= 0) {
                continue;
            }
            $method = $payment->paymentMethod;
            $account = $method?->is_cash ? 'CASH' : ($method?->code === 'credit' ? 'AR' : 'BANK');
            AccountService::post($account, 'credit', $net, $date, $desc, $ref, $user->id);
        }

        AccountService::post('SALES', 'debit', (float) $order->total, $date, $desc, $ref, $user->id);
    }
}
