<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Warranty extends Model
{
    use HasFactory;

    protected $table = 'warranties';

    protected $fillable = [
        'product_id', 'serial_id', 'customer_id', 'customer_name', 'customer_phone',
        'warranty_period_months', 'start_date', 'end_date', 'status', 'claim_reason',
        'business_type', 'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'warranty_period_months' => 'integer',
    ];

    public const ACTIVE = 'active';
    public const CLAIMED = 'claimed';
    public const EXPIRED = 'expired';
    public const VOID = 'void';

    public const STATUSES = [self::ACTIVE, self::CLAIMED, self::EXPIRED, self::VOID];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Whether the warranty window has lapsed (end_date before today).
     */
    public function isExpired(): bool
    {
        return $this->end_date && $this->end_date->isPast();
    }
}
