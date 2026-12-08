<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class InstallmentPayment extends Model
{
    use HasFactory;

    protected $table = 'installment_payments';

    protected $fillable = [
        'installment_plan_id', 'installment_no', 'amount', 'due_date',
        'paid_date', 'status', 'payment_method', 'pos_payment_id', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'installment_no' => 'integer',
        'due_date' => 'date',
        'paid_date' => 'date',
    ];

    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const OVERDUE = 'overdue';

    public const STATUSES = [self::PENDING, self::PAID, self::OVERDUE];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InstallmentPlan::class, 'installment_plan_id');
    }
}
