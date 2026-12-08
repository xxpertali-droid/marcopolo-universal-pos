<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TradeIn extends Model
{
    use HasFactory;

    protected $table = 'trade_ins';

    protected $fillable = [
        'trade_number', 'customer_id', 'customer_name', 'customer_phone',
        'old_product_id', 'old_product_name', 'old_serial_id', 'old_serial_number',
        'trade_value', 'new_product_id', 'new_product_name', 'new_serial_id',
        'new_serial_number', 'price_difference', 'mode', 'pos_order_id',
        'status', 'business_type', 'created_by',
    ];

    protected $casts = [
        'trade_value' => 'decimal:2',
        'price_difference' => 'decimal:2',
    ];

    public const TRADE_IN = 'trade_in';
    public const EXCHANGE = 'exchange';

    public const MODES = [self::TRADE_IN, self::EXCHANGE];

    public const COMPLETED = 'completed';
    public const VOID = 'void';

    public const STATUSES = [self::COMPLETED, self::VOID];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function oldProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'old_product_id');
    }

    public function newProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'new_product_id');
    }
}
