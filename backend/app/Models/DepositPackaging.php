<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DepositPackaging extends Model
{
    protected $table = 'deposit_packaging';

    protected $fillable = ['name', 'packaging_type', 'deposit_amount', 'business_type', 'is_active'];

    protected $casts = ['deposit_amount' => 'decimal:2', 'is_active' => 'boolean'];

    public function deposits(): HasMany
    {
        return $this->hasMany(PackagingDeposit::class);
    }
}
