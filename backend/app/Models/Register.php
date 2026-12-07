<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A physical cash register / terminal in a store. One register is opened for
 * many shifts over time (a shift is a row in `cash_registers`).
 *
 * Named `Register` because `CashRegister` already refers to the cashier SHIFT
 * in this codebase (historical naming) and must not be renamed.
 */
class Register extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'name',
        'code',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Every shift (session) ever opened on this register.
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(CashRegister::class, 'register_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
