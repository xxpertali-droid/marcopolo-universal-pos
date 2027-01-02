<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorCommission extends Model
{
    public const STATUSES = ['pending', 'approved', 'paid'];

    protected $fillable = [
        'salesman_id', 'customer_id', 'pos_order_id', 'sales_order_id', 'base_amount',
        'commission_percent', 'commission_amount', 'status', 'posted_at', 'posted_reference', 'earned_on', 'reference', 'business_type',
    ];

    protected $casts = [
        'base_amount' => 'decimal:2',
        'commission_percent' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'earned_on' => 'date',
        'posted_at' => 'datetime',
    ];

    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }
}
