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
        'license_number',
        'license_expiry',
        'verification_status',
        'verified_at',
        'verified_by',
        'verification_notes',
        'business_type',
        'payable',
        'group_id',
        'payment_terms_days',
        'is_active',
    ];

    protected $casts = [
        'payable' => 'decimal:2',
        'is_active' => 'boolean',
        'payment_terms_days' => 'integer',
        'license_expiry' => 'date',
        'verified_at' => 'datetime',
    ];

    /**
     * Column defaults mirrored on a freshly created instance so the create
     * response carries the verification state (Eloquent does not reload DB
     * defaults after insert).
     */
    protected $attributes = [
        'verification_status' => 'unverified',
        'is_active' => true,
        'payment_terms_days' => 0,
    ];

    /** Verification states for a pharmacy supplier (drug licence check). */
    public const VERIFICATION_STATUSES = ['unverified', 'verified', 'rejected', 'expired'];

    /**
     * A supplier is verified when an authorised user marked it verified and
     * its drug licence has not expired.
     */
    public function isVerified(): bool
    {
        if ($this->verification_status !== 'verified') {
            return false;
        }

        return ! $this->license_expiry || ! $this->license_expiry->isBefore(now()->startOfDay());
    }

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
    public function addPurchase(float $amount, ?string $reference, ?string $description, ?int $userId, ?string $dueDate = null): SupplierLedgerEntry
    {
        $this->payable = round((float) $this->payable + $amount, 2);
        $this->save();

        if ($dueDate === null && (int) $this->payment_terms_days > 0) {
            $dueDate = now()->addDays((int) $this->payment_terms_days)->toDateString();
        }

        return $this->ledgerEntries()->create([
            'type' => 'purchase',
            'amount' => $amount,
            'balance_after' => $this->payable,
            'due_date' => $dueDate,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }

    /**
     * Record a debit note / supplier return (payable decreases). Uses the
     * existing 'adjustment' ledger type so no enum change is needed.
     */
    public function debitNote(float $amount, ?string $reference, ?string $description, ?int $userId): SupplierLedgerEntry
    {
        $this->payable = round((float) $this->payable - $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'adjustment',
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
