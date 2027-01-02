<?php

namespace App\Services\Wholesale;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesOrderShipment;
use App\Models\SalesOrderShipmentItem;
use App\Models\Setting;
use App\Services\AccountService;
use App\Services\InvoiceNumberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Wholesale distribution workflow:
 *
 *   Sales Order → Stock Availability → Warehouse Allocation → Picking →
 *   Packing → Dispatch → Delivery → Invoice → Payment → Accounts Receivable.
 *
 * Partial fulfilment and backorders are first-class: each shipment carries the
 * quantity actually allocated; whatever remains on the order item is reported
 * as a backorder and can be shipped later.
 *
 * Stock is deducted at DISPATCH (not order creation) and the invoice is raised
 * at DELIVERY, so a cancelled shipment never touches stock or receivables.
 */
class WholesaleDistributionService
{
    public function __construct(
        private WholesalePricingService $pricing,
        private WholesaleCreditService $credit,
        private WholesaleCommissionService $commissions,
    ) {}

    /**
     * Create a sales order. Line prices are resolved by the pricing engine
     * when the caller does not supply an explicit unit_price.
     */
    public function createOrder(array $data, ?int $userId): SalesOrder
    {
        $customer = Customer::find($data['customer_id'] ?? null);
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'A valid customer is required.']);
        }
        if (! $this->belongsToActiveBusiness($customer->business_type)) {
            throw ValidationException::withMessages(['customer_id' => 'This customer belongs to another business type.']);
        }

        $orderDate = ! empty($data['order_date'])
            ? \Carbon\Carbon::parse($data['order_date'])->startOfDay()
            : now()->startOfDay();

        $applyMinOrder = \App\Support\BusinessType::activeFlagEnabled('min_order_enabled');

        return DB::transaction(function () use ($data, $userId, $customer, $orderDate, $applyMinOrder) {
            $order = SalesOrder::create([
                'order_number' => $this->nextOrderNumber(),
                'customer_id' => $customer->id,
                'salesman_id' => $data['salesman_id'] ?? $customer->salesman_id,
                'branch_id' => $data['branch_id'] ?? null,
                'status' => 'draft',
                'order_date' => $orderDate->toDateString(),
                'required_date' => $data['required_date'] ?? null,
                'discount_amount' => round((float) ($data['discount_amount'] ?? 0), 2),
                'tax' => round((float) ($data['tax'] ?? 0), 2),
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $userId,
            ]);

            $subtotal = 0.0;
            foreach ($data['items'] as $line) {
                $product = Product::find($line['product_id'] ?? null);
                if (! $product) {
                    throw ValidationException::withMessages(['items' => 'A selected product no longer exists.']);
                }
                if (! $this->belongsToActiveBusiness($product->business_type)) {
                    throw ValidationException::withMessages([
                        'items' => "Product \"{$product->name}\" belongs to another business type.",
                    ]);
                }

                $qty = round((float) ($line['quantity'] ?? 0), 3);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['items' => 'Quantity must be greater than zero.']);
                }

                if ($applyMinOrder && (int) $product->min_order_qty > 0 && $qty < (float) $product->min_order_qty) {
                    throw ValidationException::withMessages([
                        'items' => "\"{$product->name}\" has a minimum order of {$product->min_order_qty} unit(s).",
                    ]);
                }

                $unitPrice = isset($line['unit_price']) && $line['unit_price'] !== null && $line['unit_price'] !== ''
                    ? round((float) $line['unit_price'], 2)
                    : $this->pricing->priceFor($customer, $product, $qty, $orderDate);

                $lineDiscount = round((float) ($line['discount_amount'] ?? 0), 2);
                $lineTotal = round(max(0, $unitPrice * $qty - $lineDiscount), 2);
                $subtotal += $lineTotal;

                SalesOrderItem::create([
                    'sales_order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $qty,
                    'fulfilled_quantity' => 0,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $lineDiscount,
                    'line_total' => $lineTotal,
                    'batch_id' => $line['batch_id'] ?? null,
                ]);
            }

            $order->subtotal = round($subtotal, 2);
            $order->total = round(max(0, $order->subtotal - (float) $order->discount_amount + (float) $order->tax), 2);
            $order->save();

            if (! empty($data['confirm'])) {
                $order->update(['status' => 'confirmed']);
            }

            return $order->fresh('items', 'customer', 'salesman');
        });
    }

    /**
     * Confirm a draft order (stock availability is reported, backorders are
     * allowed — the order can be fulfilled as stock arrives).
     */
    public function confirm(SalesOrder $order): SalesOrder
    {
        if ($order->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'A cancelled order cannot be confirmed.']);
        }
        if ($order->status === 'draft') {
            $order->update(['status' => 'confirmed']);
        }

        return $order->fresh('items');
    }

    /**
     * Report per-line stock availability at the order's warehouse.
     *
     * @return array<int, array{product_id:int, product_name:string, required:float, available:float, shortfall:float}>
     */
    public function availability(SalesOrder $order): array
    {
        $warehouseId = $order->branch_id;

        return $order->items->map(function (SalesOrderItem $item) use ($warehouseId) {
            $remaining = $item->remainingQuantity();
            $available = (float) ($item->product?->availableAt($warehouseId) ?? 0);

            return [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'required' => $remaining,
                'available' => round($available, 3),
                'shortfall' => round(max(0, $remaining - $available), 3),
            ];
        })->values()->all();
    }

    /**
     * Allocate stock into a shipment. When no explicit items are supplied the
     * available quantity is allocated automatically (leaving any shortfall as
     * a backorder).
     */
    public function createShipment(SalesOrder $order, array $data, int $userId): SalesOrderShipment
    {
        if (in_array($order->status, ['draft', 'cancelled', 'invoiced'], true)) {
            throw ValidationException::withMessages(['status' => 'Only confirmed or in-fulfilment orders can be shipped.']);
        }

        $warehouseId = $data['warehouse_id'] ?? $order->branch_id;

        return DB::transaction(function () use ($order, $data, $userId, $warehouseId) {
            $order->load('items');
            $itemsById = $order->items->keyBy('id');

            $lines = [];
            if (! empty($data['items'])) {
                foreach ($data['items'] as $line) {
                    $item = $itemsById->get((int) ($line['sales_order_item_id'] ?? 0));
                    if (! $item) {
                        throw ValidationException::withMessages(['items' => 'A shipment line does not belong to this order.']);
                    }
                    $qty = round((float) ($line['quantity'] ?? 0), 3);
                    if ($qty <= 0) {
                        throw ValidationException::withMessages(['items' => 'Quantity must be greater than zero.']);
                    }
                    $remaining = $item->remainingQuantity();
                    if ($qty > $remaining + 0.000001) {
                        throw ValidationException::withMessages([
                            'items' => "Only {$remaining} unit(s) of \"{$item->product_name}\" remain to fulfil.",
                        ]);
                    }
                    $available = (float) $item->product->availableAt($warehouseId);
                    if ($available + 0.000001 < $qty) {
                        throw ValidationException::withMessages([
                            'items' => "Insufficient stock for \"{$item->product_name}\" (available: {$available}).",
                        ]);
                    }
                    $lines[] = ['item' => $item, 'quantity' => $qty, 'batch_id' => $line['batch_id'] ?? null];
                }
            } else {
                foreach ($order->items as $item) {
                    $remaining = $item->remainingQuantity();
                    if ($remaining <= 0) {
                        continue;
                    }
                    $available = (float) $item->product->availableAt($warehouseId);
                    $allocate = round(min($remaining, $available), 3);
                    if ($allocate > 0) {
                        $lines[] = ['item' => $item, 'quantity' => $allocate, 'batch_id' => null];
                    }
                }
            }

            if (empty($lines)) {
                throw ValidationException::withMessages([
                    'items' => 'No stock available to allocate — the order remains on backorder.',
                ]);
            }

            $shipment = SalesOrderShipment::create([
                'sales_order_id' => $order->id,
                'shipment_number' => $this->nextShipmentNumber(),
                'warehouse_id' => $warehouseId,
                'vehicle_id' => $data['vehicle_id'] ?? null,
                'driver_name' => $data['driver_name'] ?? null,
                'status' => 'pending',
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $userId,
            ]);

            foreach ($lines as $line) {
                $item = $line['item'];
                $batchId = $line['batch_id'] ?? $this->autoBatchId($item->product, $warehouseId, $line['quantity']);

                SalesOrderShipmentItem::create([
                    'sales_order_shipment_id' => $shipment->id,
                    'sales_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'batch_id' => $batchId,
                    'quantity' => $line['quantity'],
                ]);

                // Reserve the allocated units on the warehouse allocation so no
                // other sale can promise them while this shipment is open.
                if ($warehouseId) {
                    $row = \App\Models\BranchStock::where('branch_id', $warehouseId)
                        ->where('product_id', $item->product_id)
                        ->lockForUpdate()
                        ->first();
                    $row?->reserve($line['quantity']);
                }
            }

            return $shipment->fresh('items');
        });
    }

    /**
     * Advance a shipment through the fulfilment status flow.
     * picking → packed → dispatched → delivered (cancel allowed pre-dispatch).
     */
    public function advanceShipment(SalesOrderShipment $shipment, string $target, array $data = [], ?int $userId = null): SalesOrderShipment
    {
        $current = $shipment->status;

        $allowed = [
            'picking' => ['pending'],
            'packed' => ['picking', 'pending'],
            'dispatched' => ['packed'],
            'delivered' => ['dispatched'],
            'cancelled' => ['pending', 'picking', 'packed'],
        ];

        if (! isset($allowed[$target]) || ! in_array($current, $allowed[$target], true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move a shipment from '{$current}' to '{$target}'.",
            ]);
        }

        return DB::transaction(function () use ($shipment, $target, $data, $userId) {
            $order = $shipment->order;

            if ($target === 'picking') {
                $shipment->update(['status' => 'picking', 'picked_at' => now()]);
                $this->syncOrderStatus($order, 'picking');
            } elseif ($target === 'packed') {
                $shipment->update(['status' => 'packed', 'packed_at' => now()]);
                $this->syncOrderStatus($order, 'packed');
            } elseif ($target === 'dispatched') {
                $this->dispatch($shipment, $data, $userId);
            } elseif ($target === 'delivered') {
                $this->deliver($shipment, $data, $userId);
            } elseif ($target === 'cancelled') {
                $this->releaseReservations($shipment);
                $shipment->update(['status' => 'cancelled']);
            }

            return $shipment->fresh('items', 'order', 'vehicle');
        });
    }

    /**
     * Dispatch: deduct stock + batch quantity, mark the order lines fulfilled.
     */
    private function dispatch(SalesOrderShipment $shipment, array $data, ?int $userId): void
    {
        $shipment->load('items', 'order.items');
        $order = $shipment->order;
        $warehouseId = $shipment->warehouse_id ?? $order->branch_id;
        $blockExpired = (string) Setting::value('block_expired_sales', '1') !== '0';

        foreach ($shipment->items as $line) {
            $product = Product::whereKey($line->product_id)->lockForUpdate()->firstOrFail();
            $qty = round((float) $line->quantity, 3);

            if ($line->batch_id) {
                $batch = ProductBatch::whereKey($line->batch_id)->lockForUpdate()->first();
                if (! $batch) {
                    throw ValidationException::withMessages(['batch_id' => "Batch for \"{$product->name}\" no longer exists."]);
                }
                if ($batch->isRecalled() || $batch->isQuarantined()) {
                    throw ValidationException::withMessages(['batch_id' => "Batch {$batch->batch_number} of \"{$product->name}\" is recalled or quarantined."]);
                }
                if ($blockExpired && $batch->expiry_date && $batch->expiry_date->isBefore(now()->startOfDay())) {
                    throw ValidationException::withMessages(['batch_id' => "Batch {$batch->batch_number} of \"{$product->name}\" is expired."]);
                }
                if ((float) $batch->quantity + 0.000001 < $qty) {
                    throw ValidationException::withMessages(['batch_id' => "Batch {$batch->batch_number} has only {$batch->quantity} unit(s)."]);
                }
            }

            if ($warehouseId) {
                $row = \App\Models\BranchStock::where('branch_id', $warehouseId)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->first();
                $row?->release($qty);
            }

            if ($product->tracksStock()) {
                $product->adjustStock(-$qty, 'sale', 'Shipment '.$shipment->shipment_number, $userId, $warehouseId);
            }

            if ($line->batch_id) {
                $batch = ProductBatch::whereKey($line->batch_id)->lockForUpdate()->first();
                $batch->quantity = round(max(0, (float) $batch->quantity - $qty), 3);
                $batch->save();
            }

            $orderItem = $line->orderItem()->lockForUpdate()->first();
            if ($orderItem) {
                $orderItem->fulfilled_quantity = round((float) $orderItem->fulfilled_quantity + $qty, 3);
                $orderItem->save();
            }
        }

        $shipment->update([
            'status' => 'dispatched',
            'dispatched_at' => now(),
            'vehicle_id' => $data['vehicle_id'] ?? $shipment->vehicle_id,
            'driver_name' => $data['driver_name'] ?? $shipment->driver_name,
        ]);

        $this->syncOrderStatus($order, 'dispatched');
    }

    /**
     * Deliver: mark delivered and raise the invoice (credit sale + AR).
     */
    private function deliver(SalesOrderShipment $shipment, array $data, ?int $userId): void
    {
        $shipment->load('items', 'order.items', 'order.customer');
        $order = $shipment->order;

        $shipment->update(['status' => 'delivered', 'delivered_at' => now()]);

        $invoice = $this->invoiceShipment($shipment, $order, $userId);

        $order->refresh()->load('items');
        $fullyFulfilled = $order->isFullyFulfilled();
        $order->update([
            'pos_order_id' => $order->pos_order_id ?: $invoice->id,
            'invoice_number' => $order->invoice_number ?: $invoice->order_number,
            'status' => $fullyFulfilled ? 'invoiced' : 'partially_delivered',
        ]);
    }

    /**
     * Create the PosOrder invoice for a delivered shipment and post AR.
     */
    private function invoiceShipment(SalesOrderShipment $shipment, SalesOrder $order, ?int $userId): PosOrder
    {
        $shipment->load('items.orderItem', 'items.product');
        $items = $shipment->items;

        $subtotal = 0.0;
        $lines = [];
        foreach ($items as $line) {
            $qty = round((float) $line->quantity, 3);
            $unitPrice = (float) $line->orderItem->unit_price;
            $lineTotal = round($unitPrice * $qty, 2);
            $subtotal += $lineTotal;
            $lines[] = [
                'product_id' => $line->product_id,
                'product_name' => $line->orderItem->product_name,
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'line_total' => $lineTotal,
                'batch_id' => $line->batch_id,
            ];
        }
        $subtotal = round($subtotal, 2);

        $orderSubtotal = (float) $order->subtotal;
        $ratio = $orderSubtotal > 0 ? min(1, $subtotal / $orderSubtotal) : 1;
        $discountShare = round((float) $order->discount_amount * $ratio, 2);
        $taxShare = round((float) $order->tax * $ratio, 2);
        $total = round(max(0, $subtotal - $discountShare + $taxShare), 2);

        $invoiceNumber = app(InvoiceNumberService::class)->next();
        $customer = $order->customer;

        if ($customer && $total > 0) {
            $this->credit->assertCanTakeCredit($customer, $total, false);
        }

        $invoice = PosOrder::create([
            'order_number' => $invoiceNumber,
            'user_id' => $userId,
            'customer_id' => $order->customer_id,
            'branch_id' => $shipment->warehouse_id ?? $order->branch_id,
            'business_type' => Setting::activeBusinessType(),
            'subtotal' => $subtotal,
            'discount_amount' => $discountShare,
            'tax' => $taxShare,
            'total' => $total,
            'paid_amount' => 0,
            'credit_amount' => $total,
            'payment_method' => 'credit',
            'status' => 'paid',
        ]);

        foreach ($lines as $line) {
            PosOrderItem::create([
                'pos_order_id' => $invoice->id,
                'product_id' => $line['product_id'],
                'product_name' => $line['product_name'],
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'line_total' => $line['line_total'],
                'batch_id' => $line['batch_id'],
            ]);
        }

        if ($customer && $total > 0) {
            $customer->charge($total, $invoice->order_number, 'Credit sale '.$invoice->order_number, $userId, $this->credit->dueDateFor($customer));
        }

        if ($total > 0) {
            AccountService::post('AR', 'debit', $total, now()->toDateString(), 'Credit sale '.$invoice->order_number, $invoice->order_number, $userId);
            AccountService::post('SALES', 'credit', $total, now()->toDateString(), 'Credit sale '.$invoice->order_number, $invoice->order_number, $userId);
        }

        $this->commissions->recordForSalesOrder($order, $invoice, $customer);

        $shipment->update(['pos_order_id' => $invoice->id]);

        return $invoice;
    }

    /**
     * Cancel an order: release any open shipment reservations and cancel the
     * order. A dispatched/delivered order cannot be cancelled.
     */
    public function cancelOrder(SalesOrder $order): SalesOrder
    {
        if ($order->shipments()->whereIn('status', ['dispatched', 'delivered'])->exists()) {
            throw ValidationException::withMessages([
                'status' => 'A dispatched order cannot be cancelled.',
            ]);
        }

        foreach ($order->shipments()->whereIn('status', ['pending', 'picking', 'packed'])->get() as $shipment) {
            $this->releaseReservations($shipment);
            $shipment->update(['status' => 'cancelled']);
        }
        $order->update(['status' => 'cancelled']);

        return $order->fresh('items');
    }

    private function releaseReservations(SalesOrderShipment $shipment): void
    {
        $shipment->loadMissing('items');
        $warehouseId = $shipment->warehouse_id ?? $shipment->order?->branch_id;
        if (! $warehouseId) {
            return;
        }

        foreach ($shipment->items as $line) {
            $row = \App\Models\BranchStock::where('branch_id', $warehouseId)
                ->where('product_id', $line->product_id)
                ->lockForUpdate()
                ->first();
            $row?->release((float) $line->quantity);
        }
    }

    /**
     * Remaining (unfulfilled) quantities across an order — the backorder list.
     */
    public function backorders(): array
    {
        return SalesOrder::with('items', 'customer:id,name')
            ->whereIn('status', ['confirmed', 'picking', 'packed', 'dispatched', 'partially_delivered'])
            ->get()
            ->flatMap(function (SalesOrder $order) {
                return $order->items
                    ->filter(fn (SalesOrderItem $i) => $i->remainingQuantity() > 0)
                    ->map(fn (SalesOrderItem $i) => [
                        'sales_order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'customer_id' => $order->customer_id,
                        'customer' => $order->customer?->name,
                        'status' => $order->status,
                        'product_id' => $i->product_id,
                        'product_name' => $i->product_name,
                        'ordered' => (float) $i->quantity,
                        'fulfilled' => (float) $i->fulfilled_quantity,
                        'backorder' => $i->remainingQuantity(),
                    ]);
            })
            ->values()
            ->all();
    }

    private function syncOrderStatus(SalesOrder $order, string $status): void
    {
        $order->refresh();
        if (in_array($order->status, ['invoiced', 'cancelled'], true)) {
            return;
        }
        $order->update(['status' => $status]);
    }

    private function autoBatchId(Product $product, ?int $warehouseId, float $qty): ?int
    {
        if (! $product->batch_tracking) {
            return null;
        }

        $batch = ProductBatch::where('product_id', $product->id)
            ->whereNull('recalled_at')
            ->whereNull('quarantined_at')
            ->when($warehouseId, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $warehouseId)->orWhereNull('branch_id')))
            ->where('quantity', '>=', $qty)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', now()->toDateString()))
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->first();

        return $batch?->id;
    }

    private function nextOrderNumber(): string
    {
        $base = 'SO-'.now()->format('ymd');
        $n = 0;
        while (SalesOrder::where('order_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function nextShipmentNumber(): string
    {
        $base = 'SHP-'.now()->format('ymd');
        $n = 0;
        while (SalesOrderShipment::where('shipment_number', $base.($n ? '-'.$n : ''))->exists()) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }
}
