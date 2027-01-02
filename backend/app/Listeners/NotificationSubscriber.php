<?php

namespace App\Listeners;

use App\Events\CashRegisterChanged;
use App\Events\ExpenseRecorded;
use App\Events\LowStockDetected;
use App\Events\PaymentReceived;
use App\Events\ProductExpiringDetected;
use App\Events\PurchaseReceived;
use App\Events\RefundProcessed;
use App\Events\SaleCompleted;
use App\Events\UserAccountChanged;
use App\Services\NotificationService;

/**
 * Maps real business events to in-app notifications. Every notification is a
 * genuine record created only when the corresponding event actually happens.
 */
class NotificationSubscriber
{
    public function onSaleCompleted(SaleCompleted $e): void
    {
        $branch = $e->order->branch_id;
        NotificationService::notifyAdmins(
            'sale',
            'New sale completed',
            "Order {$e->order->order_number} · " . ($e->order->customer ?: 'Walk-in'),
            [
                'order_id' => $e->order->id,
                'order_number' => $e->order->order_number,
                'total' => (float) $e->order->total,
                'target_url' => '/admin/orders',
            ],
            'normal',
            $branch,
            'sale-' . $e->order->id,
        );
    }

    public function onRefundProcessed(RefundProcessed $e): void
    {
        NotificationService::notifyAdmins(
            'refund',
            'Refund processed',
            "Order {$e->order->order_number} was refunded",
            [
                'order_id' => $e->order->id,
                'order_number' => $e->order->order_number,
                'target_url' => '/admin/returns',
            ],
            'high',
            $e->order->branch_id,
            'refund-' . $e->order->id,
        );
    }

    public function onExpenseRecorded(ExpenseRecorded $e): void
    {
        NotificationService::notifyAdmins(
            'expense',
            'Expense recorded',
            ($e->expense->category ?? 'Expense') . ' · ' . $e->expense->description,
            [
                'expense_id' => $e->expense->id,
                'amount' => (float) $e->expense->amount,
                'target_url' => '/admin/expenses',
            ],
            'normal',
            $e->expense->branch_id,
            'expense-' . $e->expense->id,
        );
    }

    public function onPaymentReceived(PaymentReceived $e): void
    {
        $label = $e->payableType === 'supplier' ? 'Supplier' : 'Customer';
        $name = $e->entity->name ?? 'Account';
        NotificationService::notifyAdmins(
            'payment',
            "{$label} payment received",
            "{$name} · {$e->amount}",
            [
                'payable_type' => $e->payableType,
                'entity_id' => $e->entity->id ?? null,
                'amount' => $e->amount,
                'target_url' => $e->payableType === 'supplier' ? '/admin/supplier-payables' : '/admin/customer-udhaar',
            ],
            'normal',
            null,
            'payment-' . $e->payableType . '-' . ($e->entity->id ?? 0),
        );
    }

    public function onPurchaseReceived(PurchaseReceived $e): void
    {
        NotificationService::notifyAdmins(
            'purchase',
            'Purchase received',
            "Supplier: " . ($e->purchase->supplier->name ?? '—') . " · " . $e->purchase->reference,
            [
                'purchase_id' => $e->purchase->id,
                'total' => (float) $e->purchase->total,
                'target_url' => '/admin/purchase-history',
            ],
            'normal',
            $e->purchase->branch_id,
            'purchase-' . $e->purchase->id,
        );
    }

    public function onCashRegisterChanged(CashRegisterChanged $e): void
    {
        $verb = $e->action === 'open' ? 'opened' : 'closed';
        NotificationService::notifyAdmins(
            'register',
            "Cash register {$verb}",
            "Register #{$e->register->id} {$verb}",
            [
                'register_id' => $e->register->id,
                'action' => $e->action,
                'target_url' => '/admin/cash-register',
            ],
            $e->action === 'close' ? 'high' : 'normal',
            $e->register->branch_id,
            'register-' . $e->register->id . '-' . $e->action,
        );
    }

    public function onLowStockDetected(LowStockDetected $e): void
    {
        NotificationService::notifyAdmins(
            'low_stock',
            'Low stock alert',
            "{$e->product->name} · {$e->product->stock_quantity} left (min {$e->product->low_stock_threshold})",
            [
                'product_id' => $e->product->id,
                'sku' => $e->product->sku,
                'stock' => (int) $e->product->stock_quantity,
                'target_url' => '/admin/low-stock',
            ],
            'high',
            null,
            'low_stock-' . $e->product->id,
        );
    }

    public function onUserAccountChanged(UserAccountChanged $e): void
    {
        $verb = $e->action === 'created' ? 'created' : 'updated';
        NotificationService::notifyAdmins(
            'user',
            "User {$verb}",
            "{$e->target->name} ({$e->target->role}) was {$verb}",
            [
                'user_id' => $e->target->id,
                'target_url' => '/admin/users',
            ],
            'normal',
            $e->target->branch_id,
            'user-' . $e->target->id . '-' . $e->action,
        );
    }

    public function onProductExpiringDetected(ProductExpiringDetected $e): void
    {
        $days = $e->product->expiryDaysLeft();
        $when = $days === null ? 'unknown' : ($days < 0 ? 'expired' : "in {$days} day(s)");

        NotificationService::notifyAdmins(
            'expiry',
            'Product expiring soon',
            "{$e->product->name} expires {$when} (" . optional($e->product->expiry_date)->format('Y-m-d') . ") · {$e->product->stock_quantity} in stock",
            [
                'product_id' => $e->product->id,
                'sku' => $e->product->sku,
                'expiry_date' => optional($e->product->expiry_date)->toDateString(),
                'days_left' => $days,
                'stock' => (int) $e->product->stock_quantity,
                'target_url' => '/admin/products',
            ],
            'high',
            null,
            'expiry-' . $e->product->id,
        );
    }

    /**
     * A manual stock adjustment moved an unusual amount. High priority so an
     * admin can review it promptly; deduped per product + day so repeated edits
     * do not spam.
     */
    public function onUnusualStockAdjustment(\App\Events\UnusualStockAdjustment $e): void
    {
        $signed = ($e->change > 0 ? '+' : '') . $e->change;
        NotificationService::notifyAdmins(
            'low_stock',
            'Unusual stock adjustment',
            "{$e->product->name}: {$e->before} → {$e->after} ({$signed}) · {$e->type}" . ($e->reason ? " · {$e->reason}" : ''),
            [
                'product_id' => $e->product->id,
                'sku' => $e->product->sku,
                'before' => $e->before,
                'after' => $e->after,
                'change' => $e->change,
                'type' => $e->type,
                'reason' => $e->reason,
                'target_url' => '/admin/stock-history',
            ],
            'high',
            null,
            'unusual-stock-' . $e->product->id . '-' . now()->toDateString(),
        );
    }

    public function subscribe($events): void
    {
        $events->listen(SaleCompleted::class, [self::class, 'onSaleCompleted']);
        $events->listen(RefundProcessed::class, [self::class, 'onRefundProcessed']);
        $events->listen(ExpenseRecorded::class, [self::class, 'onExpenseRecorded']);
        $events->listen(PaymentReceived::class, [self::class, 'onPaymentReceived']);
        $events->listen(PurchaseReceived::class, [self::class, 'onPurchaseReceived']);
        $events->listen(CashRegisterChanged::class, [self::class, 'onCashRegisterChanged']);
        $events->listen(LowStockDetected::class, [self::class, 'onLowStockDetected']);
        $events->listen(UserAccountChanged::class, [self::class, 'onUserAccountChanged']);
        $events->listen(ProductExpiringDetected::class, [self::class, 'onProductExpiringDetected']);
        $events->listen(\App\Events\UnusualStockAdjustment::class, [self::class, 'onUnusualStockAdjustment']);
    }
}
