<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Validation\ValidationException;

class Customer extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'business_type',
        'balance',
        'group_id',
        'card_number',
        'price_level',
        'salesman_id',
        'route_id',
        'credit_limit',
        'credit_due_days',
        'loyalty_points',
        'total_spent',
        'is_active',
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'credit_limit' => 'decimal:2',
        'loyalty_points' => 'integer',
        'total_spent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * Scope to customers of the ACTIVE business type. Untagged (legacy, shared
     * customer-book) customers are treated as belonging — the documented "safe
     * migration" behaviour. Only a customer explicitly tagged with a different
     * business type is excluded, so business A can never reach business B's
     * customer by ID.
     */
    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PosOrder::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CustomerLedgerEntry::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'group_id');
    }

    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    /**
     * The price a product is billed at for this customer, based on their price
     * level. Wholesale / Dealer customers use the product's wholesale_price when
     * set; Retail customers (and anything without a level) use selling_price.
     * A customer-group discount (e.g. VIP / member) is then applied on top.
     */
    public function priceFor(Product $product): float
    {
        $price = (float) $product->selling_price;

        if (in_array($this->price_level, ['wholesale', 'dealer'], true)) {
            $wholesale = (float) $product->wholesale_price;
            if ($wholesale > 0) {
                $price = $wholesale;
            }
        }

        // Customer-group discount: a group configured with a discount_percent
        // (membership / VIP) reduces the effective unit price for its members.
        $groupDiscount = (float) ($this->group?->discount_percent ?? 0);
        if ($groupDiscount > 0) {
            $price = round($price * (1 - $groupDiscount / 100), 2);
        }

        return $price;
    }

    public function loyaltyEntries(): HasMany
    {
        return $this->hasMany(CustomerLoyaltyEntry::class);
    }

    /**
     * The effective credit limit: the customer's own value, else the group's.
     */
    public function effectiveCreditLimit(): ?float
    {
        if ($this->credit_limit !== null) {
            return (float) $this->credit_limit;
        }

        return $this->group?->credit_limit !== null ? (float) $this->group->credit_limit : null;
    }

    /**
     * True when the customer is over their credit limit (outstanding > limit).
     */
    public function isOverCreditLimit(): bool
    {
        $limit = $this->effectiveCreditLimit();

        return $limit !== null && (float) $this->balance > $limit;
    }

    /**
     * Accrue loyalty points (default 1 point per whole currency unit spent, or
     * the configured earn rate) and track lifetime spend, writing an auditable
     * ledger entry. Call inside a transaction on a completed sale. Returns the
     * ledger row (or null when the amount accrues no whole points).
     */
    public function accrueLoyalty(float $amount, ?string $reference = null, ?string $description = null, ?int $userId = null): ?CustomerLoyaltyEntry
    {
        $this->total_spent = round((float) $this->total_spent + $amount, 2);
        // Configurable earn rate (Retail loyalty rules): points = floor(amount × rate).
        // Defaults to 1 so existing 1-point-per-currency behaviour is unchanged.
        $earnRate = (float) \App\Models\Setting::value('loyalty_earn_rate', 1);
        $points = (int) floor($amount * $earnRate);
        if ($points > 0) {
            $this->loyalty_points = (int) $this->loyalty_points + $points;
        }
        $this->save();

        if ($points <= 0) {
            return null;
        }

        return $this->loyaltyEntries()->create([
            'points' => $points,
            'balance_after' => (int) $this->loyalty_points,
            'type' => 'earned',
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }

    /**
     * Redeem loyalty points for a discount (1 point = 1 currency unit). Throws
     * a ValidationException when the balance is insufficient. Call inside a
     * transaction. Returns the ledger row.
     */
    public function redeemLoyalty(int $points, ?string $reference = null, ?string $description = null, ?int $userId = null): CustomerLoyaltyEntry
    {
        if ($points <= 0) {
            throw ValidationException::withMessages(['points' => 'Points to redeem must be greater than zero.']);
        }
        if ((int) $this->loyalty_points < $points) {
            throw ValidationException::withMessages(['points' => 'The customer does not have enough loyalty points.']);
        }

        $this->loyalty_points = (int) $this->loyalty_points - $points;
        $this->save();

        return $this->loyaltyEntries()->create([
            'points' => -$points,
            'balance_after' => (int) $this->loyalty_points,
            'type' => 'redeemed',
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }

    /**
     * Reverse the loyalty entries for a sale when it is refunded: earned points
     * are clawed back (never below zero — already-spent points are not chased),
     * and redeemed points are returned to the balance. Call inside a transaction.
     */
    public function reverseLoyaltyForReference(?string $reference, ?int $userId = null): void
    {
        if (! $reference) {
            return;
        }

        $entries = $this->loyaltyEntries()->where('reference', $reference)->get();

        foreach ($entries as $entry) {
            $pts = (int) $entry->points;

            if ($entry->type === 'earned' && $pts > 0) {
                $deduct = min($pts, (int) $this->loyalty_points);
                if ($deduct <= 0) {
                    continue;
                }
                $this->loyalty_points = (int) $this->loyalty_points - $deduct;
                $this->save();
                $this->loyaltyEntries()->create([
                    'points' => -$deduct,
                    'balance_after' => (int) $this->loyalty_points,
                    'type' => 'redeemed',
                    'reference' => 'REV-'.$reference,
                    'description' => 'Refund reversal '.$reference,
                    'user_id' => $userId,
                ]);
            } elseif ($entry->type === 'redeemed' && $pts < 0) {
                $this->loyalty_points = (int) $this->loyalty_points + abs($pts);
                $this->save();
                $this->loyaltyEntries()->create([
                    'points' => abs($pts),
                    'balance_after' => (int) $this->loyalty_points,
                    'type' => 'earned',
                    'reference' => 'REV-'.$reference,
                    'description' => 'Refund reversal '.$reference,
                    'user_id' => $userId,
                ]);
            }
        }
    }

    /**
     * Record a credit sale (customer owes more). Call inside a transaction.
     */
    public function charge(float $amount, ?string $reference, ?string $description, ?int $userId): CustomerLedgerEntry
    {
        $this->balance = round((float) $this->balance + $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'sale',
            'amount' => $amount,
            'balance_after' => $this->balance,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }

    /**
     * Record a payment received (customer owes less). Call inside a transaction.
     */
    public function receivePayment(float $amount, ?string $reference, ?string $description, ?int $userId): CustomerLedgerEntry
    {
        $this->balance = round((float) $this->balance - $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'payment',
            'amount' => $amount,
            'balance_after' => $this->balance,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }
}
