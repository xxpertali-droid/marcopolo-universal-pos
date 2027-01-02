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
        'is_distributor',
        'distributor_commission_percent',
        'salesman_id',
        'route_id',
        'territory_id',
        'credit_limit',
        'credit_due_days',
        'credit_hold',
        'portal_token',
        'portal_password',
        'portal_last_login_at',
        'loyalty_points',
        'total_spent',
        'is_active',
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'credit_limit' => 'decimal:2',
        'distributor_commission_percent' => 'decimal:2',
        'loyalty_points' => 'integer',
        'total_spent' => 'decimal:2',
        'is_active' => 'boolean',
        'is_distributor' => 'boolean',
        'credit_hold' => 'boolean',
        'portal_last_login_at' => 'datetime',
    ];

    protected $hidden = ['portal_token', 'portal_password'];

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

    public function territory(): BelongsTo
    {
        return $this->belongsTo(Territory::class);
    }

    public function priceLists(): HasMany
    {
        return $this->hasMany(CustomerPriceList::class);
    }

    public function salesReturns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(SalesOrder::class);
    }

    /**
     * The price level used for pricing: a distributor customer is always
     * 'distributor' (unless explicitly set), otherwise the stored level.
     */
    public function effectivePriceLevel(): string
    {
        if ($this->is_distributor) {
            return 'distributor';
        }

        return $this->price_level ?: 'retail';
    }

    /**
     * The price a product is billed at for this customer.
     *
     * In the wholesale vertical the full pricing engine resolves the price
     * (customer price list → quantity tier → bulk discount → price level →
     * group discount). Other verticals keep the original level-based rule so
     * existing behaviour is unchanged.
     */
    public function priceFor(Product $product, float $quantity = 1, ?\Carbon\Carbon $date = null): float
    {
        $isWholesale = \App\Models\Setting::activeBusinessType() === \App\Support\BusinessType::WHOLESALE
            || \App\Support\BusinessType::activeModuleEnabled('wholesale_store');

        if ($isWholesale) {
            return app(\App\Services\Wholesale\WholesalePricingService::class)
                ->priceFor($this, $product, $quantity, $date);
        }

        $price = (float) $product->selling_price;

        if (in_array($this->price_level, ['wholesale', 'dealer', 'distributor'], true)) {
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
        // Membership-tier multiplier: a VIP group earns more points per unit than
        // the base rate (1.0 default, so non-tiered customers are unchanged).
        $tierMultiplier = (float) ($this->group?->loyalty_multiplier ?? 1);
        $points = (int) floor($amount * $earnRate * $tierMultiplier);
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
     * When no explicit due date is given the customer's credit period
     * (credit_due_days) sets the due date; 0 days = due on receipt.
     */
    public function charge(float $amount, ?string $reference, ?string $description, ?int $userId, ?string $dueDate = null): CustomerLedgerEntry
    {
        $this->balance = round((float) $this->balance + $amount, 2);
        $this->save();

        if ($dueDate === null && (int) $this->credit_due_days > 0) {
            $dueDate = now()->addDays((int) $this->credit_due_days)->toDateString();
        }

        return $this->ledgerEntries()->create([
            'type' => 'sale',
            'amount' => $amount,
            'balance_after' => $this->balance,
            'due_date' => $dueDate,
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

    /**
     * Record a credit note / sales return (customer owes less). Uses the
     * existing 'adjustment' ledger type so no schema enum change is needed.
     * Call inside a transaction.
     */
    public function creditNote(float $amount, ?string $reference, ?string $description, ?int $userId): CustomerLedgerEntry
    {
        $this->balance = round((float) $this->balance - $amount, 2);
        $this->save();

        return $this->ledgerEntries()->create([
            'type' => 'adjustment',
            'amount' => $amount,
            'balance_after' => $this->balance,
            'reference' => $reference,
            'description' => $description,
            'user_id' => $userId,
        ]);
    }
}
