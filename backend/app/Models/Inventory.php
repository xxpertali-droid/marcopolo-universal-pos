<?php

namespace App\Models;

use App\Models\Concerns\ScopesToUserBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Store-wise inventory balance for one product at one store.
 *
 * `quantity` is on-hand, `reserved_quantity` is committed to open/held orders
 * (not sellable), and `reorder_level` is the restock threshold. Sellable stock
 * is `quantity - reserved_quantity`.
 *
 * This is the NEW store-wise source of truth; the legacy `products.stock_quantity`
 * and `branch_stock` tables are untouched so existing endpoints keep working.
 */
class Inventory extends Model
{
    use HasFactory;
    use ScopesToUserBranch;

    protected $table = 'inventory';

    protected $fillable = [
        'branch_id',
        'product_id',
        'quantity',
        'reserved_quantity',
        'reorder_level',
    ];

    protected $casts = [
        'quantity' => \App\Casts\Quantity::class,
        'reserved_quantity' => \App\Casts\Quantity::class,
        'reorder_level' => \App\Casts\Quantity::class,
    ];

    protected $appends = ['available_quantity', 'is_low_stock'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Units actually sellable at this store (on-hand minus reserved).
     */
    public function getAvailableQuantityAttribute(): float
    {
        return max(0, (float) $this->quantity - (float) $this->reserved_quantity);
    }

    /**
     * True when on-hand stock has fallen to or below the reorder level.
     */
    public function getIsLowStockAttribute(): bool
    {
        return (float) $this->reorder_level > 0 && (float) $this->quantity <= (float) $this->reorder_level;
    }

    /**
     * Reserve units for an open/held order. Returns false when insufficient
     * sellable stock remains. Call inside a transaction.
     */
    public function reserve(float|int $quantity): bool
    {
        if ($this->available_quantity < $quantity) {
            return false;
        }

        $this->increment('reserved_quantity', $quantity);

        return true;
    }

    /**
     * Release a reservation (order cancelled / held order abandoned).
     */
    public function release(float|int $quantity): void
    {
        $this->decrement('reserved_quantity', min($quantity, (float) $this->reserved_quantity));
    }

    public function scopeLowStock($query)
    {
        return $query->whereColumn('quantity', '<=', 'reorder_level')
            ->where('reorder_level', '>', 0);
    }

    /**
     * On-hand stock is zero (nothing sellable at this store).
     */
    public function scopeOutOfStock($query)
    {
        return $query->where('quantity', '=', 0);
    }
}

