<?php

namespace App\Services;

use App\Models\InvoiceSequence;
use App\Models\PosOrder;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Concurrency-safe invoice numbering.
 *
 * The number is allocated from a row-locked sequence (see invoice_sequences)
 * so two concurrent sales can never receive the same order_number, then the
 * caller's insert is wrapped in a bounded retry that recomputes the number on
 * the rare unique-violation it can still hit. This is the single allocation
 * point for PosOrder.order_number.
 */
class InvoiceNumberService
{
    /** Maximum allocation attempts before giving up (safety valve). */
    public const MAX_ATTEMPTS = 5;

    /**
     * The configured invoice prefix (e.g. 'POS-', 'INV-'). Central so the
     * receipt, the controller and the sequence all agree on one format.
     */
    public function resolvePrefix(): string
    {
        $prefix = (string) Setting::value('invoice_prefix', 'POS-');
        return $prefix !== '' ? $prefix : 'POS-';
    }

    /**
     * Allocate the next invoice number for a prefix (default: the configured
     * invoice prefix). Locks the sequence row for the duration of the caller's
     * transaction, so concurrent allocations are serialized.
     *
     * Called inside an existing DB transaction by the sale controllers; the
     * lock is held until that transaction commits.
     */
    public function next(?string $prefix = null): string
    {
        $prefix = $prefix ?: $this->resolvePrefix();

        return DB::transaction(function () use ($prefix) {
            // Retry the rare seed race (two first-time callers for a brand-new
            // prefix both try to insert the row; one loses on the PK and retries).
            $seq = null;
            for ($attempt = 0; $attempt < self::MAX_ATTEMPTS && ! $seq; $attempt++) {
                $seq = InvoiceSequence::where('prefix', $prefix)->lockForUpdate()->first();
                if ($seq) {
                    break;
                }
                try {
                    $seq = InvoiceSequence::create([
                        'prefix' => $prefix,
                        'next_value' => $this->seedFromExisting($prefix),
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Lost the insert race (the row now exists) -> loop and lock it.
                    $seq = null;
                }
            }

            if (! $seq) {
                throw new \RuntimeException("Could not allocate an invoice number for prefix '{$prefix}'.");
            }

            // Safety guard: if records were inserted outside the sequence (e.g.
            // a data import or backfill), never hand out a number that already
            // exists — jump the sequence above the current MAX instead.
            $max = $this->maxExistingFor($prefix);
            if ($seq->next_value <= $max) {
                $seq->next_value = $max + 1;
                $seq->save();
            }

            $number = $seq->next_value;
            $seq->increment('next_value');

            return $prefix.$number;
        });
    }

    /**
     * The highest existing numeric suffix for a prefix, or null when none.
     */
    protected function maxExistingFor(string $prefix): ?int
    {
        $max = PosOrder::where('order_number', 'like', $prefix.'%')
            ->selectRaw('MAX(CAST(SUBSTRING(order_number, ?) AS UNSIGNED)) as m', [strlen($prefix) + 1])
            ->value('m');

        return $max !== null ? (int) $max : null;
    }

    /**
     * The next number to use for a prefix that has no sequence row yet: one
     * above the highest existing numeric suffix, or the historical 1001 start.
     */
    protected function seedFromExisting(string $prefix): int
    {
        return ($this->maxExistingFor($prefix) ?? 1000) + 1;
    }

    /**
     * Bounded retry wrapper: run the callable; if it throws a unique/integrity
     * violation (SQLSTATE 23000), the transaction rolled back so re-run it with
     * a freshly allocated number. Guarantees the returned order never carries a
     * duplicate order_number.
     *
     * The callable receives an **allocator** (`callable(): string`) that it must
     * invoke INSIDE its own DB transaction. Allocating inside the transaction
     * means a rollback also rolls back the sequence increment, so a failed sale
     * never burns an invoice number (no gaps). If the unit of work still hits a
     * unique violation on order_number, the sequence is bumped above any
     * existing number so the retry allocates a fresh, non-colliding value.
     *
     * @template T
     * @param  callable(callable():string):T  $attempt  receives the allocator
     * @return T
     */
    public function withRetry(callable $attempt, ?string $prefix = null): mixed
    {
        $prefix = $prefix ?: $this->resolvePrefix();
        $lastError = null;

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            try {
                return $attempt(fn (): string => $this->next($prefix));
            } catch (\Illuminate\Database\QueryException $e) {
                // A unique violation on order_number (or any integrity error) ->
                // the whole transaction (incl. the sequence increment) rolled
                // back; force the sequence past any existing number and retry
                // with a fresh allocation.
                $lastError = $e;
                if (! $this->isIntegrityViolation($e)) {
                    throw $e;
                }
                $this->bumpAboveExisting($prefix);
                Log::warning("Invoice number collided; retrying.", ['attempt' => $i + 1]);
            }
        }

        throw new \RuntimeException('Could not allocate a unique invoice number after '.self::MAX_ATTEMPTS.' attempts.', 0, $lastError);
    }

    /**
     * Force the sequence row above the highest existing numeric suffix for a
     * prefix, so the next allocation is guaranteed to be unused. Called after a
     * collision so the retry does not hand out the same number again.
     */
    protected function bumpAboveExisting(string $prefix): void
    {
        $max = $this->maxExistingFor($prefix);
        if ($max === null) {
            return;
        }

        DB::transaction(function () use ($prefix, $max) {
            $seq = InvoiceSequence::where('prefix', $prefix)->lockForUpdate()->first();
            if ($seq && $seq->next_value <= $max) {
                $seq->next_value = $max + 1;
                $seq->save();
            }
        });
    }

    protected function isIntegrityViolation(\Illuminate\Database\QueryException $e): bool
    {
        $code = $e->errorInfo[0] ?? null;
        return $code === '23000' || $code === '23505' || $code === '1062';
    }
}
