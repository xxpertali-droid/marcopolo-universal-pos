<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Purchase extends Model
{
    protected $fillable = [
        'supplier_id', 'user_id', 'reference', 'invoice_number', 'notes', 'subtotal', 'tax', 'expenses', 'total',
        'paid_amount', 'credit_amount', 'status', 'purchase_date', 'due_date',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'expenses' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'purchase_date' => 'date',
        'due_date' => 'date',
    ];

    /**
     * True when every item has been received in full.
     */
    public function isFullyReceived(): bool
    {
        return $this->items->every(fn ($i) => (float) $i->received_quantity >= (float) $i->quantity);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    /**
     * Restrict a query to purchases of the ACTIVE business type (via the item
     * products; legacy untagged products count as belonging — safe migration).
     * Keeps purchase history and reports free of other businesses' records.
     * Not applied to the create path (a purchase is created under the active
     * business and its products are validated).
     */
    public function scopeInActiveBusiness($query)
    {
        return $query->whereHas('items.product', function ($q) {
            $q->where(Setting::activeBusinessScope());
        });
    }
}
