<?php

namespace App\Models;

use App\Models\Concerns\ScopesToUserBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class StockAdjustment extends Model
{
    use HasFactory;
    use ScopesToUserBranch;

    /**
     * A single-product adjustment stores its product columns directly on the
     * row (legacy shape, e.g. created by Product::adjustStock). A BATCH
     * adjustment leaves those null and owns lines in stock_adjustment_items.
     */
    protected $fillable = [
        'product_id',
        'user_id',
        'branch_id',
        'type',
        'quantity_change',
        'stock_before',
        'stock_after',
        'reason',
        'reference',
        'notes',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Line items when this is a batch adjustment (header-only row).
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class);
    }

    /**
     * True when the adjustment is a header-only document that owns line items.
     */
    public function isBatch(): bool
    {
        return $this->product_id === null;
    }
}
