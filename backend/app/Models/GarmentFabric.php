<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentFabric extends Model
{
    protected $fillable = [
        'business_type', 'name', 'code', 'composition', 'unit',
        'cost_per_unit', 'color', 'supplier_id', 'is_active',
    ];

    protected $casts = [
        'cost_per_unit' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(GarmentFabricStock::class, 'fabric_id');
    }
}
