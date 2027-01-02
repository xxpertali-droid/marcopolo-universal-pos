<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Return Merchandise Authorisation — a device sent back to the supplier for
 * repair, replacement or credit.
 */
class RmaRequest extends Model
{
    protected $table = 'rma_requests';

    protected $fillable = [
        'rma_number', 'supplier_id', 'product_id', 'serial_id', 'customer_id',
        'customer_name', 'customer_phone', 'reason', 'claim_type', 'status',
        'supplier_rma_number', 'sent_at', 'resolved_at', 'resolution_notes',
        'business_type', 'created_by',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public const PENDING = 'pending';
    public const SENT = 'sent';
    public const REPLACEMENT_RECEIVED = 'replacement_received';
    public const CREDITED = 'credited';
    public const REJECTED = 'rejected';
    public const CLOSED = 'closed';

    public const STATUSES = [
        self::PENDING, self::SENT, self::REPLACEMENT_RECEIVED,
        self::CREDITED, self::REJECTED, self::CLOSED,
    ];

    public const CLAIM_TYPES = ['repair', 'replacement', 'credit'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'serial_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
