<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A return of dispensed medicine to the pharmacy (patient return). The sale
 * line's batch is restored when the item is marked restocked; a returned item
 * is only restocked when the lot is still sellable (not expired / not
 * recalled / not quarantined) — see MedicineReturnService.
 */
class MedicineReturn extends Model
{
    use HasFactory;

    protected $fillable = [
        'return_number', 'pos_order_id', 'customer_id', 'patient_id', 'reason',
        'total', 'status', 'business_type', 'created_by',
    ];

    protected $casts = [
        'total' => 'decimal:2',
    ];

    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function items(): HasMany
    {
        return $this->hasMany(MedicineReturnItem::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
