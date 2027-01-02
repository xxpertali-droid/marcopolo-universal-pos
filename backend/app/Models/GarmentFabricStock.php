<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentFabricStock extends Model
{
    protected $fillable = [
        'business_type', 'fabric_id', 'roll_number', 'quantity', 'unit',
        'cost_per_unit', 'branch_id', 'supplier_id', 'status', 'created_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'cost_per_unit' => 'decimal:2',
    ];

    public function fabric(): BelongsTo
    {
        return $this->belongsTo(GarmentFabric::class, 'fabric_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(GarmentFabricMovement::class, 'fabric_stock_id');
    }
}
