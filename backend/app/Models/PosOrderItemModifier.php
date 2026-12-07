<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PosOrderItemModifier extends Model
{
    use HasFactory;

    protected $table = 'pos_order_item_modifiers';

    protected $fillable = [
        'pos_order_item_id', 'modifier_group_id', 'modifier_option_id',
        'group_name', 'option_name', 'extra_price', 'quantity',
    ];

    protected $casts = [
        'extra_price' => 'decimal:2',
        'quantity' => 'decimal:3',
    ];

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(ModifierOption::class, 'modifier_option_id');
    }
}
