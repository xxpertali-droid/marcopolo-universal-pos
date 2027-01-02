<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared "create a POS order (invoice) from line items" primitive.
 *
 * Used by the GENERAL vertical's recurring-invoice scheduler and service-order
 * conversion so both produce a real, financially-posted invoice without
 * duplicating the order/stock/ledger wiring. The quotation convert path uses
 * its own inline logic (it has a stricter product-ownership/availability
 * contract); this service is the general-purpose entry for billing a customer
 * from a set of lines, where a line may reference a catalog product OR be a
 * free-form service line (no product, never stock-checked).
 */
class SaleFromItemsService
{
    public function __construct(private InvoiceNumberService $invoiceNumbers)
    {
    }

    /**
     * Create and post an invoice.
     *
     * @param  array<int, array{product_id?: int, title?: string, name?: string, sku?: string, quantity: float|int, unit_price: float}>  $items
     * @param  array{prefix?: string, payment_method?: string, paid_amount?: float, discount?: float, customer_id?: int|null, user_id?: int|null, created_by?: int|null, branch_id?: int|null, business_type?: string|null, source?: string}  $options
     */
    public function create(array $items, array $options = []): PosOrder
    {
        return $this->invoiceNumbers->withRetry(
            function (callable $allocateNumber) use ($items, $options) {
                return DB::transaction(function () use ($allocateNumber, $items, $options) {
                    $orderNumber = $allocateNumber();
                    $method = $options['payment_method'] ?? 'credit';
                    $userId = $this->resolveUserId($options);
                    $branchId = $options['branch_id'] ?? null;

                    $subtotal = 0.0;
                    $normalized = [];
                    foreach ($items as $line) {
                        $qty = max(0, (float) ($line['quantity'] ?? 1));
                        $price = max(0, (float) ($line['unit_price'] ?? 0));
                        $subtotal += $price * $qty;
                        $normalized[] = [
                            'product_id' => $line['product_id'] ?? null,
                            'title' => $line['title'] ?? $line['name'] ?? null,
                            'quantity' => $qty,
                            'unit_price' => round($price, 2),
                            'line_total' => round($price * $qty, 2),
                        ];
                    }

                    $discount = round((float) ($options['discount'] ?? 0), 2);
                    $taxable = round($subtotal - $discount, 2);
                    $tax = round($taxable * Setting::taxRate(), 2);
                    $total = round($taxable + $tax, 2);

                    $paidAmount = $total;
                    $creditAmount = 0.0;
                    if ($method === 'credit') {
                        $paidAmount = 0;
                        $creditAmount = $total;
                    } elseif ($method === 'partial') {
                        $paidAmount = round((float) ($options['paid_amount'] ?? 0), 2);
                        $creditAmount = round($total - $paidAmount, 2);
                    }

                    $register = $userId
                        ? CashRegister::where('user_id', $userId)->where('status', 'open')->latest('id')->first()
                        : null;

                    $order = PosOrder::create([
                        'order_number' => $orderNumber,
                        'user_id' => $userId,
                        'customer_id' => $options['customer_id'] ?? null,
                        'cash_register_id' => $register?->id,
                        'branch_id' => $branchId,
                        'business_type' => $options['business_type'] ?? Setting::activeBusinessType(),
                        'subtotal' => round($subtotal, 2),
                        'tax' => $tax,
                        'discount_amount' => $discount,
                        'total' => $total,
                        'paid_amount' => $paidAmount,
                        'credit_amount' => $creditAmount,
                        'payment_method' => $method,
                        'status' => 'paid',
                    ]);

                    foreach ($normalized as $i => $line) {
                        $product = null;
                        if (! empty($line['product_id'])) {
                            $product = Product::find($line['product_id']);
                        }
                        PosOrderItem::create([
                            'pos_order_id' => $order->id,
                            'product_id' => $product?->id,
                            'product_name' => $line['title'] ?? $product?->name ?? 'Service',
                            'unit_price' => $line['unit_price'],
                            'quantity' => $line['quantity'],
                            'line_total' => $line['line_total'],
                        ]);
                        // Only a tracked product deducts physical stock. A service
                        // line (no product, or tracks_stock=false) never does.
                        if ($product && $product->tracksStock()) {
                            $product->adjustStock(-$line['quantity'], 'sale', $options['source'] ?? 'Invoice '.$orderNumber, $userId, $branchId);
                        }
                    }

                    if ($creditAmount > 0 && ! empty($options['customer_id'])) {
                        $customer = Customer::find($options['customer_id']);
                        if ($customer) {
                            $customer->charge($creditAmount, $order->order_number, $options['source'] ?? 'Credit '.$orderNumber, $userId);
                        }
                    }

                    $this->postToLedger($order, $method, $total, $paidAmount, $creditAmount, $userId);

                    return $order;
                });
            }
        );
    }

    /**
     * Resolve a non-null user for the invoice. pos_orders.user_id is NOT NULL,
     * so a scheduler-driven generation (no request user) must attribute the
     * invoice to the schedule's creator or, failing that, the first active
     * admin/super-owner. An invoice can never be created without a user.
     */
    private function resolveUserId(array $options): ?int
    {
        if (! empty($options['user_id'])) {
            return (int) $options['user_id'];
        }
        if (! empty($options['created_by'])) {
            return (int) $options['created_by'];
        }

        $fallback = \App\Models\User::whereIn('role', ['super_owner', 'admin'])
            ->where('status', 'active')
            ->value('id');

        if ($fallback === null) {
            throw new \RuntimeException('A user is required to create an invoice.');
        }

        return (int) $fallback;
    }

    /**
     * Post a balanced double-entry row for the invoice.
     */
    private function postToLedger(PosOrder $order, string $method, float $total, float $paidAmount, float $creditAmount, ?int $userId): void
    {
        $date = now()->toDateString();
        $desc = 'Sale '.$order->order_number;

        if ($method === 'cash') {
            AccountService::post('CASH', 'debit', $total, $date, $desc, $order->order_number, $userId);
        } elseif (in_array($method, ['card', 'mobile'], true)) {
            AccountService::post('BANK', 'debit', $total, $date, $desc, $order->order_number, $userId);
        } else {
            if ($paidAmount > 0) {
                AccountService::post('CASH', 'debit', $paidAmount, $date, $desc, $order->order_number, $userId);
            }
            if ($creditAmount > 0) {
                AccountService::post('AR', 'debit', $creditAmount, $date, $desc, $order->order_number, $userId);
            }
        }

        AccountService::post('SALES', 'credit', $total, $date, $desc, $order->order_number, $userId);
    }
}
