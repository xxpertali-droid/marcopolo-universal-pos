<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPaymentBatch;
use App\Models\SupplierPaymentBatchItem;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bulk supplier payment processor.
 *
 * A bulk payment is ONE submission that settles several suppliers in a single
 * atomic batch. Every supplier is locked, validated against its live
 * outstanding payable, paid (full or partial), given its own ledger entry and
 * its own GL posting, and recorded under a unique batch reference + per-supplier
 * transaction reference. A client-supplied idempotency key makes a retried
 * submission a no-op instead of a double payment.
 *
 * Accounting invariant: for every batch, total paid = sum of the item amounts,
 * and the CASH/BANK credit equals that same total. Nothing is ever deducted
 * without the matching AP debit + account credit being posted in the same
 * transaction, so a failure anywhere rolls the whole batch back.
 */
class SupplierBulkPaymentService
{
    /**
     * Map a tender method to the GL account the money leaves from.
     */
    private const METHOD_ACCOUNT = [
        'cash' => 'CASH',
        'bank_transfer' => 'BANK',
        'jazzcash' => 'CASH',
        'easypaisa' => 'CASH',
    ];

    /**
     * @param  array<int, array{supplier_id: int, amount: float|int|string}>  $payments
     */
    public function process(
        array $payments,
        string $paymentMethod,
        ?int $accountId,
        string $paymentDate,
        ?string $referenceNumber,
        ?string $notes,
        ?string $idempotencyKey,
        User $user,
    ): SupplierPaymentBatch {
        if ($payments === []) {
            throw ValidationException::withMessages(['payments' => 'At least one supplier payment is required.']);
        }

        if (! isset(self::METHOD_ACCOUNT[$paymentMethod])) {
            throw ValidationException::withMessages(['payment_method' => 'The selected payment method is not supported.']);
        }

        $methodAccountCode = self::METHOD_ACCOUNT[$paymentMethod];
        $accountCode = $accountId !== null ? null : $methodAccountCode;

        return DB::transaction(function () use ($payments, $paymentMethod, $accountId, $accountCode, $methodAccountCode, $paymentDate, $referenceNumber, $notes, $idempotencyKey, $user) {
            // Idempotency: a retried submission (same key) returns the original
            // batch untouched rather than posting a second payment.
            if ($idempotencyKey) {
                $existing = SupplierPaymentBatch::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing->load('items.supplier:id,name,payable');
                }
            }

            $account = null;
            if ($accountId !== null) {
                $account = Account::whereKey($accountId)->first();
                if (! $account || ! $account->is_active) {
                    throw ValidationException::withMessages(['account_id' => 'The selected account is invalid or inactive.']);
                }
                if ($account->code !== $methodAccountCode) {
                    throw ValidationException::withMessages(['account_id' => 'The selected account does not match the payment method.']);
                }
            } else {
                AccountService::ensureSystemAccounts();
                $account = AccountService::account($methodAccountCode);
            }

            // Lock every supplier row, fetch their live payable, and validate.
            $supplierIds = collect($payments)->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique()->values();
            $locked = Supplier::whereKey($supplierIds)->lockForUpdate()->get()->keyBy('id');

            if ($locked->count() !== $supplierIds->count()) {
                throw ValidationException::withMessages(['payments' => 'One or more suppliers do not exist.']);
            }

            // Enforce active-business ownership: a supplier explicitly tagged
            // with another business type is foreign (untagged = safe migration).
            $activeType = Setting::activeBusinessType();
            foreach ($locked as $supplier) {
                if ($supplier->business_type !== null && $supplier->business_type !== $activeType) {
                    throw ValidationException::withMessages([
                        'payments' => "Supplier {$supplier->name} belongs to another business type.",
                    ]);
                }
            }

            $batch = SupplierPaymentBatch::create([
                'batch_reference' => 'BSP-'.now()->format('YmdHis').'-'.strtoupper(substr(md5((string) random_int(1, 999999).now()->timestamp), 0, 6)),
                'idempotency_key' => $idempotencyKey,
                'user_id' => $user->id,
                'account_id' => $account->id,
                'payment_method' => $paymentMethod,
                'total_amount' => 0,
                'status' => SupplierPaymentBatch::STATUS_COMPLETED,
                'payment_date' => $paymentDate,
                'reference_number' => $referenceNumber,
                'notes' => $notes,
                'supplier_count' => 0,
            ]);

            $total = 0.0;
            $completed = 0;
            $partial = 0;
            $seen = [];

            foreach ($payments as $i => $line) {
                $supplierId = (int) ($line['supplier_id'] ?? 0);
                if (isset($seen[$supplierId])) {
                    throw ValidationException::withMessages(["payments.$i.supplier_id" => 'A supplier appears more than once in the batch.']);
                }
                $seen[$supplierId] = true;

                /** @var Supplier|null $supplier */
                $supplier = $locked->get($supplierId);
                if (! $supplier) {
                    throw ValidationException::withMessages(["payments.$i.supplier_id" => 'Supplier does not exist.']);
                }

                $outstanding = round((float) $supplier->payable, 2);
                $amount = round((float) ($line['amount'] ?? 0), 2);

                if ($amount <= 0) {
                    throw ValidationException::withMessages(["payments.$i.amount" => 'Each payment amount must be greater than zero.']);
                }
                if ($outstanding <= 0) {
                    throw ValidationException::withMessages(["payments.$i.amount" => "Supplier has no outstanding payable ({$supplier->name})."]);
                }
                if ($amount > $outstanding + 0.001) {
                    throw ValidationException::withMessages(["payments.$i.amount" => "Payment exceeds the outstanding payable ({$supplier->name}: ".number_format($outstanding, 2).")."]);
                }

                $itemStatus = $amount >= $outstanding - 0.001
                    ? SupplierPaymentBatchItem::STATUS_COMPLETED
                    : SupplierPaymentBatchItem::STATUS_PARTIAL;
                if ($itemStatus === SupplierPaymentBatchItem::STATUS_COMPLETED) {
                    $completed++;
                } else {
                    $partial++;
                }

                // Deduct the payable + write the supplier ledger entry.
                $ref = 'PAY-BSP-'.$batch->batch_reference.'-S'.$supplier->id;
                $ledger = $supplier->paySupplier($amount, $ref, 'Bulk supplier payment '.$batch->batch_reference, $user->id);
                $remaining = round($outstanding - $amount, 2);
                $total += $amount;

                // Per-supplier GL: debit AP, credit the payment account.
                AccountService::post('AP', 'debit', $amount, $paymentDate, 'Bulk supplier payment '.$ref, $ref, $user->id);
                AccountService::post($account->code, 'credit', $amount, $paymentDate, 'Bulk supplier payment '.$ref, $ref, $user->id);

                $batch->items()->create([
                    'supplier_id' => $supplier->id,
                    'transaction_reference' => $ref,
                    'outstanding_before' => $outstanding,
                    'amount_paid' => $amount,
                    'remaining_after' => $remaining,
                    'status' => $itemStatus,
                    'ledger_entry_id' => $ledger->id,
                ]);
            }

            $batchStatus = $partial > 0
                ? ($completed > 0 ? SupplierPaymentBatch::STATUS_PARTIAL : SupplierPaymentBatch::STATUS_PARTIAL)
                : SupplierPaymentBatch::STATUS_COMPLETED;

            $batch->update([
                'total_amount' => round($total, 2),
                'supplier_count' => count($payments),
                'status' => $batchStatus,
            ]);

            return $batch->load('items.supplier:id,name,payable');
        });
    }
}
