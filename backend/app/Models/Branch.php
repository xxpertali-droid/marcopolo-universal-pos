<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = ['name', 'code', 'address', 'phone', 'is_active', 'is_warehouse'];

    protected $casts = ['is_active' => 'boolean', 'is_warehouse' => 'boolean'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PosOrder::class);
    }

    public function stock(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }

    /**
     * Physical cash registers located at this store.
     */
    public function registers(): HasMany
    {
        return $this->hasMany(Register::class);
    }

    /**
     * Store-wise inventory balances at this store.
     */
    public function inventory(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }

    /**
     * Products assigned to this store (null-branch products are shared).
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Cashier shifts opened at this store.
     */
    public function cashRegisters(): HasMany
    {
        return $this->hasMany(CashRegister::class);
    }
}
