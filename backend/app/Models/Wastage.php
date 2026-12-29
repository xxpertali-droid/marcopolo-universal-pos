<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Wastage extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id', 'batch_id', 'production_order_id', 'batch_number', 'quantity', 'reason',
        'spoilage_type', 'value', 'entry_date', 'notes', 'business_type', 'entered_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'value' => 'decimal:2',
        'entry_date' => 'date',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }
}

