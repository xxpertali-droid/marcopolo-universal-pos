<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyPrice extends Model
{
    protected $table = 'daily_prices';

    protected $fillable = ['product_id', 'price_date', 'purchase_price', 'selling_price', 'business_type', 'user_id', 'notes'];

    protected $casts = [
        'price_date' => 'date',
        'purchase_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
