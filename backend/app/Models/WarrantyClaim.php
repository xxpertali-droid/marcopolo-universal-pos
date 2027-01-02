<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A warranty claim raised against a registered warranty / serial.
 */
class WarrantyClaim extends Model
{
    protected $table = 'warranty_claims';

    protected $fillable = [
        'claim_number', 'warranty_id', 'serial_id', 'product_id', 'customer_id',
        'customer_name', 'customer_phone', 'issue', 'status', 'resolution',
        'claim_date', 'resolved_at', 'business_type', 'created_by',
    ];

    protected $casts = [
        'claim_date' => 'date',
        'resolved_at' => 'datetime',
    ];

    public const OPEN = 'open';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const IN_REPAIR = 'in_repair';
    public const RESOLVED = 'resolved';
    public const CLOSED = 'closed';

    public const STATUSES = [self::OPEN, self::APPROVED, self::REJECTED, self::IN_REPAIR, self::RESOLVED, self::CLOSED];

    public function warranty(): BelongsTo
    {
        return $this->belongsTo(Warranty::class);
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'serial_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
