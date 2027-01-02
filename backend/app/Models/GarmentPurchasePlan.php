<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentPurchasePlan extends Model
{
    protected $fillable = [
        'business_type', 'plan_number', 'supplier_id', 'season',
        'collection_id', 'status', 'total_cost', 'notes', 'created_by',
    ];

    protected $casts = ['total_cost' => 'decimal:2'];

    public function items(): HasMany
    {
        return $this->hasMany(GarmentPurchasePlanItem::class, 'plan_id');
    }
}
