<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentStoreTransfer extends Model
{
    public const STATUSES = ['pending', 'in_transit', 'received', 'cancelled'];

    protected $fillable = [
        'business_type', 'transfer_number', 'from_branch_id', 'to_branch_id',
        'status', 'notes', 'created_by',
    ];

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GarmentTransferItem::class, 'transfer_id');
    }
}
