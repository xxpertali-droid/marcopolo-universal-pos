<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class MedicineReturnItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'medicine_return_id', 'product_id', 'product_batch_id', 'product_name',
        'quantity', 'unit_price', 'line_total', 'restocked',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'restocked' => 'boolean',
    ];

    public function medicineReturn(): BelongsTo
    {
        return $this->belongsTo(MedicineReturn::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }
}
