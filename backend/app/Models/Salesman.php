<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Salesman extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'phone', 'email', 'territory_id', 'commission_percent', 'monthly_target',
        'business_type', 'is_active',
    ];

    protected $casts = [
        'commission_percent' => 'decimal:2',
        'monthly_target' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function territory(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Territory::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }
}
