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
        'product_id', 'serial_id', 'device_brand', 'device_model', 'issue_description',
        'status', 'technician', 'diagnosis_notes', 'parts_cost', 'labour_charges',
        'estimated_cost', 'advance_paid', 'balance_due', 'delivery_date',
        'business_type', 'created_by',
    ];

    protected $casts = [
        'parts_cost' => 'decimal:2',
        'labour_charges' => 'decimal:2',
        'estimated_cost' => 'decimal:2',
        'advance_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'delivery_date' => 'date',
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

    public function parts(): HasMany
    {
        return $this->hasMany(RepairJobPart::class);
    }

    /**
     * Total charge = parts + labour. Recompute the balance due against advance.
     */
    public function recomputeBalance(): void
    {
        $this->parts_cost = round((float) $this->parts()->sum('total'), 2);
        $this->balance_due = round(
            (float) $this->parts_cost + (float) $this->labour_charges - (float) $this->advance_paid,
            2
        );
        $this->save();
    }
}
