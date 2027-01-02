<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Services\AccountService;
use Illuminate\Validation\ValidationException;

/**
 * Records sale tenders as one or more payment lines so a sale can be settled
 * across several methods (split payment) and each tender is attributable to a
 * shift. The legacy single `pos_orders.payment_method` column is kept in step
 * (dominant method) so existing reports and the frontend keep working.
 */
class PaymentService
{
    /**
     * Record the tender lines for an order. Call INSIDE the caller's DB
     * transaction; throws ValidationException (rolling back) when the lines do
     * not settle the order.
     *
     * $postLedger: when true (standalone POST /orders/{id}/payments), the
     * double-entry journal is posted for the tenders being recorded — one debit
     * per method bucket (cash → CASH, card/transfer/mobile → BANK, credit → AR)
     * and a single SALES credit. The order-creation path already posts the GL
     * itself from paid/credit totals, so it leaves this false to avoid
     * double-posting.
     *
     * @param  array<int, array{method_code?: string, method_id?: int, amount: float, change?: float, reference?: string}>  $lines
     */
    public function recordForOrder(PosOrder $order, array $lines, ?int $cashRegisterId = null, ?int $userId = null, bool $postLedger = false): array
    {
        $total = (float) $order->total;

        if ($lines === []) {
            throw ValidationException::withMessages([
                'payments' => 'At least one payment line is required.',
            ]);
        }

        $rows = [];
        $netTotal = 0.0;
        $paidTotal = 0.0;
        $creditTotal = 0.0;
        $byAmount = [];

        foreach ($lines as $i => $line) {
            $method = $this->resolveMethod($line);
            $amount = round((float) ($line['amount'] ?? 0), 2);
            $change = round((float) ($line['change'] ?? 0), 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    "payments.$i.amount" => 'Each payment amount must be greater than zero.',
                ]);
            }
            if ($change < 0 || $change > $amount) {
                throw ValidationException::withMessages([
                    "payments.$i.change" => 'Change cannot be negative or exceed the amount tendered.',
                ]);
            }

            $net = round($amount - $change, 2);
            $netTotal += $net;

            if ($method->code === 'credit') {
                $creditTotal += $net;
            } else {
                $paidTotal += $net;
            }

            $byAmount[$method->code] = ($byAmount[$method->code] ?? 0) + $net;

            $rows[] = [
                'payment_method_id' => $method->id,
                'cash_register_id' => $cashRegisterId,
                'amount' => $amount,
                'change_amount' => $change,
                'reference' => $line['reference'] ?? null,
                'status' => Payment::STATUS_PAID,
                'paid_at' => now(),
            ];
        }

        if (abs($netTotal - $total) > 0.01) {
            throw ValidationException::withMessages([
                'payments' => 'The payment lines must settle the order total exactly. Expected '.number_format($total, 2).', got '.number_format($netTotal, 2).'.',
            ]);
        }

        if ($creditTotal > 0 && ! $order->customer_id) {
            throw ValidationException::withMessages([
                'payments' => 'A customer is required when a sale is paid on credit.',
            ]);
        }

        $payments = [];
        foreach ($rows as $row) {
            $payments[] = $order->payments()->create($row);
        }

        // Keep the legacy single-method column consistent with the split: the
        // dominant method becomes `payment_method`, and paid/credit follow the
        // net tenders. A wholly-credit sale records method=credit.
        $dominant = array_key_first($byAmount);
        if ($creditTotal > $paidTotal || ($paidTotal == 0 && $creditTotal > 0)) {
            $dominant = 'credit';
        }

        $order->update([
            'payment_method' => $this->legacyMethodCode($dominant ?: 'card'),
            'paid_amount' => round($paidTotal, 2),
            'credit_amount' => round($creditTotal, 2),
        ]);

        if ($postLedger) {
            $this->postTenderLedger($order, $lines, $userId);
        }

        return $payments;
    }

    /**
     * Post the double-entry journal for the tenders just recorded. The lines
     * settle the order total exactly (validated by the caller), so the entry is
     * balanced: debit each tender's account (cash → CASH, credit → AR, else
     * BANK) for its net, and credit SALES for the order total. Mirrors
     * OrderController::postSplitSaleToLedger so a standalone payment records
     * the same accounts a sale created via POST /orders would.
     *
     * Idempotent against the order-creation path: if the sale was already
     * posted to the ledger under this order's number (POST /orders), this does
     * nothing — re-posting would double-count revenue. Only an order that was
     * never journaled gets the sale entry from here.
     *
     * @param  array<int, array{amount: float, change?: float}>  $lines
     */
    private function postTenderLedger(PosOrder $order, array $lines, ?int $userId): void
    {
        AccountService::ensureSystemAccounts();

        $alreadyPosted = \App\Models\AccountTransaction::where('reference', $order->order_number)->exists();
        if ($alreadyPosted) {
            return;
        }

        $date = now()->toDateString();
        $desc = 'Sale '.$order->order_number;

        foreach ($lines as $line) {
            $method = $this->resolveMethod($line);
            $net = round((float) ($line['amount'] ?? 0) - (float) ($line['change'] ?? 0), 2);
            if ($net <= 0) {
                continue;
            }
            $account = $method->code === 'credit' ? 'AR' : ($method->is_cash ? 'CASH' : 'BANK');
            AccountService::post($account, 'debit', $net, $date, $desc, $order->order_number, $userId);
        }

        AccountService::post('SALES', 'credit', (float) $order->total, $date, $desc, $order->order_number, $userId);
    }

    /**
     * Map a tender code to the legacy `pos_orders.payment_method` enum value.
     * The enum is ('card','cash','mobile','credit','partial','bank_transfer',
     * 'easypaisa','jazzcash','room'); the canonical `mobile_wallet` code is
     * stored as the legacy `mobile` value.
     */
    private function legacyMethodCode(string $method): string
    {
        $method = strtolower(trim($method));
        $valid = ['card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer', 'easypaisa', 'jazzcash', 'room'];
        if (in_array($method, $valid, true)) {
            return $method;
        }
        if ($method === 'mobile_wallet') {
            return 'mobile';
        }

        return 'card';
    }

    /**
     * The total net already settled against an order (excluding refunded/voided).
     */
    public function settled(PosOrder $order): float
    {
        return round(
            (float) $order->payments()
                ->where('status', Payment::STATUS_PAID)
                ->get()
                ->sum(fn ($p) => (float) $p->amount - (float) $p->change_amount),
            2
        );
    }

    private function resolveMethod(array $line): PaymentMethod
    {
        if (! empty($line['method_id'])) {
            $method = PaymentMethod::find($line['method_id']);
        } elseif (! empty($line['method_code'])) {
            $method = PaymentMethod::where('code', $line['method_code'])->first();
        } else {
            $method = null;
        }

        if (! $method || ! $method->is_active) {
            throw ValidationException::withMessages([
                'payments' => 'A selected payment method is invalid or disabled.',
            ]);
        }

        return $method;
    }
}
