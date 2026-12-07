<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ModifierOption extends Model
{
    use HasFactory;

    protected $fillable = [
        'modifier_group_id', 'name', 'extra_price', 'is_default', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'extra_price' => 'decimal:2',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }
}
