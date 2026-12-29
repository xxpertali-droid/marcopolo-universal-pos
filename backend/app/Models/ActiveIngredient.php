<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Active ingredient / salt (e.g. Amoxicillin, Clavulanic acid). Used by the
 * drug-interaction reference data and by medicine alternatives.
 */
class ActiveIngredient extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'business_type'];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
