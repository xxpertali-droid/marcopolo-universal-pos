<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class RepairJob extends Model
{
    use HasFactory;

    protected $table = 'repair_jobs';

    protected $fillable = [
        'job_number', 'customer_id', 'customer_name', 'customer_phone',
        'product_id', 'serial_id', 'service_center_id', 'device_brand', 'device_model',
        'issue_description', 'status', 'approval_status', 'approved_at', 'received_at',
        'delivered_at', 'technician', 'technician_id', 'inspection_notes', 'diagnosis_notes',
        'parts_cost', 'labour_charges', 'other_charges', 'estimated_cost', 'advance_paid',
        'balance_due', 'delivery_date', 'repair_warranty_days', 'warranty_end_date',
        'priority', 'business_type', 'created_by',
    ];

    protected $casts = [
        'parts_cost' => 'decimal:2',
        'labour_charges' => 'decimal:2',
        'other_charges' => 'decimal:2',
        'estimated_cost' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'delivery_date' => 'date',
        'approved_at' => 'datetime',
        'received_at' => 'datetime',
        'delivered_at' => 'datetime',
        'repair_warranty_days' => 'integer',
        'warranty_end_date' => 'date',
    ];

    public const RECEIVED = 'received';
    public const DIAGNOSED = 'diagnosed';
    public const IN_PROGRESS = 'in_progress';
    public const READY = 'ready';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::RECEIVED, self::DIAGNOSED, self::IN_PROGRESS, self::READY,
        self::DELIVERED, self::CANCELLED,
    ];

    public const APPROVAL_PENDING = 'pending';
    public const APPROVAL_APPROVED = 'approved';
    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_STATUSES = [
        self::APPROVAL_PENDING, self::APPROVAL_APPROVED, self::APPROVAL_REJECTED,
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class);
    }

    public function serviceCenter(): BelongsTo
    {
        return $this->belongsTo(ServiceCenter::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(Technician::class, 'technician_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(RepairJobPart::class);
    }

    /**
     * Total charge = parts + labour + other charges. Recompute the balance due
     * against advance.
     */
    public function recomputeBalance(): void
    {
        $this->parts_cost = round((float) $this->parts()->sum('total'), 2);
        $this->balance_due = round(
            (float) $this->parts_cost
            + (float) $this->labour_charges
            + (float) $this->other_charges
            - (float) $this->advance_paid,
            2
        );
        $this->save();
    }

    /**
     * Total charge (parts + labour + other) regardless of advance paid.
     */
    public function totalCharges(): float
    {
        return round((float) $this->parts_cost + (float) $this->labour_charges + (float) $this->other_charges, 2);
    }
}
