<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A gift voucher with a spendable balance. Redeeming reduces the balance;
 * the balance is what the POS deducts at billing.
 */
class GiftVoucher extends Model
{
    use HasFactory;

    public const STATUSES = ['active', 'redeemed', 'expired', 'void'];

    protected $fillable = [
        'code', 'customer_id', 'issued_to', 'original_value', 'balance',
        'issued_date', 'expiry_date', 'status', 'business_type', 'created_by',
    ];

    protected $casts = [
        'original_value' => 'decimal:2',
        'balance' => 'decimal:2',
        'issued_date' => 'date',
        'expiry_date' => 'date',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Whether the voucher can be spent right now (active + not expired + balance left).
     */
    public function isRedeemable(): bool
    {
        return $this->status === 'active'
            && (float) $this->balance > 0
            && ($this->expiry_date === null || $this->expiry_date->isFuture());
    }

    /**
     * Spend an amount off the voucher. Returns the voucher; refuses over-spend.
     */
    public function redeem(float $amount): self
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Redemption amount must be greater than zero.');
        }
        if (! $this->isRedeemable()) {
            throw new \InvalidArgumentException('This voucher is not redeemable.');
        }
        if ($amount > (float) $this->balance) {
            throw new \InvalidArgumentException('Redemption exceeds the remaining balance ('.$this->balance.').');
        }

        $this->balance = round((float) $this->balance - $amount, 2);
        if ((float) $this->balance <= 0) {
            $this->balance = 0;
            $this->status = 'redeemed';
        }
        $this->save();

        return $this;
    }
}
