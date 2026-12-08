<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductSerial extends Model
{
    use HasFactory;

    protected $table = 'product_serials';

    protected $fillable = [
        'product_id',
        'product_batch_id',
        'serial_number',
        'status',
        'pos_order_item_id',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    public const IN_STOCK = 'in_stock';
    public const SOLD = 'sold';
    public const RETURNED = 'returned';

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function posOrderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }
}
