<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * An insurance claim against a dispensed sale: what the provider is asked to
 * cover, what was approved and the patient's copay. The claim is a financial
 * record — it does not change the order's paid amount by itself.
 */
class InsuranceClaim extends Model
{
    use HasFactory;

    protected $fillable = [
        'claim_number', 'insurance_provider_id', 'pos_order_id', 'customer_id',
        'patient_id', 'policy_number', 'member_name', 'claim_amount',
        'approved_amount', 'patient_copay', 'status', 'notes', 'business_type',
        'created_by',
    ];

    protected $casts = [
        'claim_amount' => 'decimal:2',
        'approved_amount' => 'decimal:2',
        'patient_copay' => 'decimal:2',
    ];

    public const STATUSES = ['pending', 'submitted', 'approved', 'partially_approved', 'rejected', 'paid'];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
