<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Dosage form (Tablet, Capsule, Syrup, Injection, Cream, Inhaler ...).
 */
class DosageForm extends Model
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
