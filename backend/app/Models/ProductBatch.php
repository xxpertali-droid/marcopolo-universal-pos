<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductBatch extends Model
{
    use HasFactory;

    protected $table = 'product_batches';

    protected $fillable = [
        'product_id',
        'branch_id',
        'purchase_id',
        'supplier_id',
        'batch_number',
        'manufacturing_date',
        'expiry_date',
        'cost_price',
        'selling_price',
        'storage_requirement',
        'requires_cold_chain',
        'location',
        'quantity',
        'received_at',
        'recalled_at',
        'recall_reason',
        'recall_notice_id',
        'quarantined_at',
        'quarantine_reason',
    ];

    protected $casts = [
        'manufacturing_date' => 'date',
        'expiry_date' => 'date',
        'cost_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'requires_cold_chain' => 'boolean',
        'quantity' => \App\Casts\Quantity::class,
        'received_at' => 'datetime',
        'recalled_at' => 'datetime',
        'quarantined_at' => 'datetime',
    ];

    /**
     * Whether this lot has been recalled / quarantined and may no longer be
     * sold. A recalled batch is excluded from the FEFO sale pool.
     */
    public function isRecalled(): bool
    {
        return $this->recalled_at !== null;
    }

    /**
     * Whether this lot is held in quarantine (cold-chain excursion, quality
     * hold). A quarantined lot is excluded from the FEFO sale pool exactly
     * like a recalled lot, but it can be released without reversing a recall.
     */
    public function isQuarantined(): bool
    {
        return $this->quarantined_at !== null;
    }

    /**
     * Whether this lot may still be dispensed: not recalled, not quarantined,
     * in stock, and not expired. This is the single "sellable" predicate the
     * FEFO pool and the sale engine use.
     */
    public function isSellable(): bool
    {
        if ($this->isRecalled() || $this->isQuarantined()) {
            return false;
        }
        if ((float) $this->quantity <= 0) {
            return false;
        }
        if ($this->expiry_date && $this->expiry_date->isBefore(now()->startOfDay())) {
            return false;
        }

        return true;
    }

    /**
     * Batches that are sellable: not recalled, not quarantined, with quantity
     * on hand. Used by the FEFO sale pool so a recalled/quarantined lot is
     * never dispensed.
     */
    public function scopeSellable($query)
    {
        return $query->whereNull('recalled_at')->whereNull('quarantined_at');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function recallNotice(): BelongsTo
    {
        return $this->belongsTo(StockRecall::class, 'recall_notice_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }
}

