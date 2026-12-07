<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    protected $fillable = [
        'code', 'name', 'type', 'opening_balance', 'parent_id', 'is_system', 'is_active',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function transactions(): HasMany
    {
        return $this->hasMany(AccountTransaction::class);
    }

    /**
     * Accounts whose balance rises with debits (assets, expenses).
     */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }

    /**
     * Current balance = opening + net movement (sign depends on normal balance).
     * Returns a 2-decimal string for consistent JSON/display.
     */
    public function balance(): string
    {
        $sum = $this->transactions()
            ->selectRaw("SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END) as net")
            ->value('net');

        $net = (float) $sum;
        $opening = (float) $this->opening_balance;
        $value = $this->isDebitNormal() ? $opening + $net : $opening - $net;

        return number_format(round($value, 2), 2, '.', '');
    }
}
