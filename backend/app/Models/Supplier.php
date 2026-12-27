<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Supplier extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'business_type',
        'payable',
        'group_id',
    ];

    protected $casts = [
        'payable' => 'decimal:2',
    ];

    /**
     * Scope to suppliers of the ACTIVE business type. Untagged (legacy, shared
     * supplier-book) suppliers are treated as belonging — the documented "safe
     * migration" behaviour. Only a supplier explicitly tagged with a different
     * business type is excluded, so business A can never reach business B's
     * supplier by ID.
     */
    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(SupplierLedgerEntry::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(SupplierGroup::class, 'group_id');
    }

    /**
     * Record a purchase on credit from the supplier (payable increases).
     * Call inside a transaction.
     */
    public function addPurchase(float $amount, ?string $reference, ?string $description, ?int $userId): SupplierLedgerEntry
    {
        $this->payable = round((float) $this->payable + $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'purchase',
            'amount' => $amount,
            'balance_after' => $this->payable,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }

    /**
     * Record a payment made to the supplier (payable decreases).
     * Call inside a transaction.
     */
    public function paySupplier(float $amount, ?string $reference, ?string $description, ?int $userId): SupplierLedgerEntry
    {
        $this->payable = round((float) $this->payable - $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'payment',
            'amount' => $amount,
            'balance_after' => $this->payable,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }
}
