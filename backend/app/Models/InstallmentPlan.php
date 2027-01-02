<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class InstallmentPlan extends Model
{
    use HasFactory;

    protected $table = 'installment_plans';

    protected $fillable = [
        'plan_number', 'customer_id', 'customer_name', 'customer_phone',
        'product_id', 'total_amount', 'down_payment', 'financed_amount',
        'months', 'interest_percent', 'monthly_installment', 'start_date',
        'next_due_date', 'status', 'finance_provider', 'finance_reference',
        'processing_fee', 'approved_at', 'business_type', 'created_by',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'down_payment' => 'decimal:2',
        'financed_amount' => 'decimal:2',
        'months' => 'integer',
        'interest_percent' => 'decimal:2',
        'monthly_installment' => 'decimal:2',
        'processing_fee' => 'decimal:2',
        'start_date' => 'date',
        'next_due_date' => 'date',
        'approved_at' => 'datetime',
    ];

    public const ACTIVE = 'active';
    public const COMPLETED = 'completed';
    public const DEFAULTED = 'defaulted';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::ACTIVE, self::COMPLETED, self::DEFAULTED, self::CANCELLED];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InstallmentPayment::class)->orderBy('installment_no');
    }

    /**
     * Total paid so far across the schedule.
     */
    public function totalPaid(): float
    {
        return round((float) $this->payments()->where('status', 'paid')->sum('amount'), 2);
    }

    /**
     * Recompute next_due_date (first unpaid, else null) and status.
     */
    public function recompute(): void
    {
        $unpaid = $this->payments()->where('status', '!=', 'paid')->orderBy('installment_no')->first();
        $this->next_due_date = $unpaid?->due_date;

        $paidCount = $this->payments()->where('status', 'paid')->count();
        if ($this->payments()->count() > 0 && $paidCount === $this->payments()->count()) {
            $this->status = self::COMPLETED;
        } elseif ($this->payments()->where('status', 'overdue')->exists()) {
            $this->status = self::DEFAULTED;
        }
        $this->save();
    }
}
