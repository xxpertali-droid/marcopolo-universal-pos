<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A generic medicine / molecule group (e.g. Paracetamol). Medicines (products)
 * point at a generic to power generic-name search and alternatives.
 * Business-scoped: a generic created under one vertical is invisible in another.
 */
class GenericMedicine extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'slug', 'description', 'business_type'];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
