<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Territory extends Model
{
    protected $fillable = ['name', 'code', 'region', 'manager_name', 'business_type', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function salesmen(): HasMany
    {
        return $this->hasMany(Salesman::class);
    }

    public function routes(): HasMany
    {
        return $this->hasMany(Route::class);
    }
}
