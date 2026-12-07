<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A return of near-expiry / expired stock to a supplier (pharmacy).
 *
 * Carries a credit-note number and the total credit value. Stock and batch
 * quantities are reduced when the return is recorded (via the controller).
 */
class SupplierReturn extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'credited', 'completed'];

    protected $fillable = [
        'supplier_id', 'return_number', 'entry_date', 'reason', 'total',
        'status', 'credit_note_no', 'business_type', 'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'total' => 'decimal:2',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierReturnItem::class);
    }
}
