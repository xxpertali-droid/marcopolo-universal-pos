<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SupplierGroup extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function suppliers(): HasMany
    {
        // The suppliers table stores the FK as `group_id` (not the default
        // `supplier_group_id`), so the relation must name it explicitly.
        return $this->hasMany(Supplier::class, 'group_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
