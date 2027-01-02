<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CustomerGroup extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'discount_percent',
        'loyalty_multiplier',
        'tier_min_spend',
        'credit_limit',
        'is_active',
    ];

    protected $casts = [
        'discount_percent' => 'decimal:2',
        'loyalty_multiplier' => 'decimal:4',
        'tier_min_spend' => 'decimal:2',
        'credit_limit' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function customers(): HasMany
    {
        // The customers table stores the FK as `group_id` (not the default
        // `customer_group_id`), so the relation must name it explicitly.
        return $this->hasMany(Customer::class, 'group_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
