<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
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
     * @param  array<int, array{method_code?: string, method_id?: int, amount: float, change?: float, reference?: string}>  $lines
     */
    public function recordForOrder(PosOrder $order, array $lines, ?int $cashRegisterId = null, ?int $userId = null): array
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
            'payment_method' => $dominant ?: 'card',
            'paid_amount' => round($paidTotal, 2),
            'credit_amount' => round($creditTotal, 2),
        ]);

        return $payments;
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
