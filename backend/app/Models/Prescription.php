<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Prescription extends Model
{
    use HasFactory;

    protected $fillable = [
        'patient_name', 'patient_phone', 'patient_id', 'patient_age', 'doctor_name', 'doctor_id',
        'note', 'attachment_path', 'attachment_mime', 'attachment_name', 'issued_date', 'valid_until',
        'refills_authorized', 'refills_used', 'is_repeat_allowed',
        'items', 'total', 'user_id', 'pos_order_id', 'status', 'business_type',
        'verification_status', 'verified_at', 'verified_by', 'pharmacist_id',
    ];

    protected $casts = [
        'items' => 'array',
        'total' => 'decimal:2',
        'patient_age' => 'integer',
        'verified_at' => 'datetime',
        'issued_date' => 'date',
        'valid_until' => 'date',
        'refills_authorized' => 'integer',
        'refills_used' => 'integer',
        'is_repeat_allowed' => 'boolean',
    ];

    public const VERIFICATION_STATUSES = ['unverified', 'verified', 'rejected'];

    /**
     * Whether this prescription has been verified by an authorised user.
     */
    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }

    /**
     * Whether this prescription can be dispensed: it must be verified, not
     * rejected, and within its validity window (when a validity date is set).
     * A prescription that has already been dispensed can only be re-dispensed
     * through the authorised repeat-refill workflow.
     */
    public function isDispensable(): bool
    {
        if ($this->verification_status === 'rejected') {
            return false;
        }
        if ($this->valid_until && $this->valid_until->isBefore(now()->startOfDay())) {
            return false;
        }

        return true;
    }

    /**
     * Remaining authorised repeats (authorised − used).
     */
    public function remainingRefills(): int
    {
        return max(0, (int) $this->refills_authorized - (int) $this->refills_used);
    }

    /**
     * Whether another repeat can be dispensed against this prescription.
     */
    public function canRepeat(): bool
    {
        return $this->is_repeat_allowed
            && $this->isDispensable()
            && $this->remainingRefills() > 0;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function pharmacist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pharmacist_id');
    }

    public function dosageRecords()
    {
        return $this->hasMany(DosageRecord::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
