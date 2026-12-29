<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransfer extends Model
{
    protected $fillable = [
        'product_id',
        'from_branch_id',
        'to_branch_id',
        'quantity',
        'batch_id',
        'user_id',
        'notes',
    ];

    protected $casts = ['quantity' => \App\Casts\Quantity::class];

    public function product(): BelongsTo
    {
        // Keep soft-deleted products visible in transfer history: a product can
        // be retired (soft-deleted) while historical transfer rows still name it.
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

