<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * An insurance provider / TPA a pharmacy bills. `coverage_percent` is the
 * default share the provider covers; a claim snapshots the actual split.
 */
class InsuranceProvider extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'code', 'contact_person', 'phone', 'email', 'address',
        'coverage_percent', 'is_active', 'business_type',
    ];

    protected $casts = [
        'coverage_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function claims(): HasMany
    {
        return $this->hasMany(InsuranceClaim::class);
    }
}
