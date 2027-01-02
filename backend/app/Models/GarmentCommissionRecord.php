<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentCommissionRecord extends Model
{
    protected $fillable = [
        'business_type', 'rule_id', 'staff_id', 'pos_order_id', 'pos_order_item_id',
        'product_id', 'sale_amount', 'commission_amount', 'status', 'period',
    ];

    protected $casts = [
        'sale_amount' => 'decimal:2',
        'commission_amount' => 'decimal:2',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
