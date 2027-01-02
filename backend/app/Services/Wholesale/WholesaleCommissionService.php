<?php

namespace App\Services\Wholesale;

use App\Models\Customer;
use App\Models\DistributorCommission;
use App\Models\PosOrder;
use App\Models\Salesman;
use App\Models\Setting;
use App\Services\AccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Distributor / sales-rep commission ledger.
 *
 * A commission row is recorded once per order (idempotent on pos_order_id +
 * salesman_id). The rate comes from the customer's distributor commission when
 * the customer is a distributor, otherwise from the salesman's commission.
 */
class WholesaleCommissionService
{
    public function recordForOrder(PosOrder $order, ?Customer $customer = null, ?int $userId = null): ?DistributorCommission
    {
        $customer ??= $order->customer_id ? Customer::find($order->customer_id) : null;
        if (! $customer) {
            return null;
        }

        $salesman = $customer->salesman_id ? Salesman::find($customer->salesman_id) : null;
        if (! $salesman) {
            return null;
        }

        $rate = $customer->is_distributor && (float) $customer->distributor_commission_percent > 0
            ? (float) $customer->distributor_commission_percent
            : (float) $salesman->commission_percent;

        if ($rate <= 0) {
            return null;
        }

        $base = round((float) $order->subtotal > 0 ? (float) $order->subtotal : (float) $order->total, 2);

        return DistributorCommission::firstOrCreate(
            ['pos_order_id' => $order->id, 'salesman_id' => $salesman->id],
            [
                'customer_id' => $customer->id,
                'base_amount' => $base,
                'commission_percent' => $rate,
                'commission_amount' => round($base * $rate / 100, 2),
                'status' => 'pending',
                'earned_on' => ($order->created_at ?? now())->toDateString(),
                'reference' => $order->order_number,
                'business_type' => Setting::activeBusinessType(),
            ]
        );
    }

    /**
     * Move a commission through pending → approved → paid, posting to the
     * general ledger exactly once per stage:
     *   approved: debit Commission Expense / credit Commission Payable
     *   paid:     debit Commission Payable / credit Cash
     * Backward transitions are refused; a commission is never posted twice.
     */
    public function updateStatus(DistributorCommission $commission, string $status, ?int $userId = null): DistributorCommission
    {
        $allowed = [
            'approved' => ['pending'],
            'paid' => ['pending', 'approved'],
        ];

        if (! isset($allowed[$status]) || ! in_array($commission->status, $allowed[$status], true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move a commission from '{$commission->status}' to '{$status}'.",
            ]);
        }

        return DB::transaction(function () use ($commission, $status, $userId) {
            $commission = DistributorCommission::whereKey($commission->getKey())->lockForUpdate()->firstOrFail();
            $amount = round((float) $commission->commission_amount, 2);
            $ref = 'COMM-'.$commission->id;

            if ($status === 'paid' && $commission->posted_at === null) {
                // Paid directly from pending: recognise the expense first.
                if ($amount > 0) {
                    AccountService::post('COMMISSION_EXPENSE', 'debit', $amount, now()->toDateString(), 'Commission earned '.$ref, $ref, $userId);
                    AccountService::post('COMMISSION_PAYABLE', 'credit', $amount, now()->toDateString(), 'Commission earned '.$ref, $ref, $userId);
                }
                $commission->update(['posted_at' => now(), 'posted_reference' => $ref]);
            }

            if ($status === 'approved' && $commission->posted_at === null) {
                if ($amount > 0) {
                    AccountService::post('COMMISSION_EXPENSE', 'debit', $amount, now()->toDateString(), 'Commission approved '.$ref, $ref, $userId);
                    AccountService::post('COMMISSION_PAYABLE', 'credit', $amount, now()->toDateString(), 'Commission approved '.$ref, $ref, $userId);
                }
                $commission->update(['posted_at' => now(), 'posted_reference' => $ref]);
            }

            if ($status === 'paid') {
                if ($amount > 0) {
                    AccountService::post('COMMISSION_PAYABLE', 'debit', $amount, now()->toDateString(), 'Commission paid '.$ref, $ref, $userId);
                    AccountService::post('CASH', 'credit', $amount, now()->toDateString(), 'Commission paid '.$ref, $ref, $userId);
                }
            }

            $commission->update(['status' => $status]);

            return $commission->fresh();
        });
    }

    /**
     * Record a commission for a delivered sales-order shipment invoice.
     */
    public function recordForSalesOrder($order, PosOrder $invoice, ?Customer $customer = null): ?DistributorCommission
    {
        $commission = $this->recordForOrder($invoice, $customer);
        if ($commission && ! $commission->sales_order_id) {
            $commission->update(['sales_order_id' => $order->id]);
        }

        return $commission;
    }
}
