<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scheduled recurring invoice for the GENERAL business vertical.
 *
 * While active, the `recurring:run` scheduler generates a real POS order
 * (invoice) for every due schedule and advances next_run_date, so a
 * subscription / retainer bills itself without manual re-entry.
 */
class RecurringInvoice extends Model
{
    public const SCHEDULES = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'];

    public const STATUSES = ['active', 'paused', 'cancelled'];

    protected $fillable = [
        'invoice_number', 'business_type', 'customer_id', 'title', 'schedule',
        'interval', 'day_of_month', 'start_date', 'next_run_date', 'end_date',
        'items', 'subtotal', 'discount_amount', 'tax', 'total',
        'payment_method', 'status', 'auto_generate', 'last_generated_at', 'created_by',
    ];

    protected $casts = [
        'items' => 'array',
        'interval' => 'integer',
        'day_of_month' => 'integer',
        'start_date' => 'date',
        'next_run_date' => 'date',
        'end_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'auto_generate' => 'boolean',
        'last_generated_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Whether the schedule is due on/after the given date (default: today).
     */
    public function isDue(?string $asOf = null): bool
    {
        $asOf = $asOf ? \Carbon\Carbon::parse($asOf) : now();

        if ($this->status !== 'active') {
            return false;
        }
        if ($this->end_date && $asOf->startOfDay()->gt($this->end_date)) {
            return false;
        }

        return $asOf->startOfDay()->gte($this->next_run_date->startOfDay());
    }

    /**
     * Advance next_run_date by one schedule interval.
     */
    public function advanceNextRun(): void
    {
        $this->next_run_date = $this->computeNextDate($this->next_run_date);
        $this->save();
    }

    /**
     * The date one schedule interval after the given date.
     */
    public function computeNextDate($from): \Carbon\Carbon
    {
        $from = \Carbon\Carbon::parse($from);
        $interval = max(1, (int) $this->interval);

        switch ($this->schedule) {
            case 'daily':
                return $from->copy()->addDays($interval);
            case 'weekly':
                return $from->copy()->addWeeks($interval);
            case 'quarterly':
                return $from->copy()->addMonths($interval * 3);
            case 'yearly':
                return $from->copy()->addYears($interval);
            case 'monthly':
            default:
                // A monthly schedule advances by interval months, optionally
                // snapping to a fixed day_of_month. addMonthsNoOverflow keeps
                // Jan 31 + 1 month on Feb 28 (never overflowing into March),
                // then day_of_month snaps to the target day (capped to the
                // month's length).
                $next = $from->copy()->addMonthsNoOverflow($interval);
                if ($this->day_of_month) {
                    $next = $next->copy()->day(min((int) $this->day_of_month, $next->daysInMonth));
                }

                return $next;
        }
    }
}
