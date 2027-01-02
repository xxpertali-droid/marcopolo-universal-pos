<?php

namespace App\Models;

use App\Models\Concerns\ScopesToUserBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransfer extends Model
{
    use ScopesToUserBranch;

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

    /**
     * A transfer touches two branches: it is visible to a branch-restricted
     * user when either the source or the destination is their branch.
     */
    public static function scopeToBranch(Builder $builder, int $branchId): void
    {
        $builder->where(function (Builder $q) use ($branchId) {
            $q->where('from_branch_id', $branchId)
                ->orWhere('to_branch_id', $branchId);
        });
    }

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

