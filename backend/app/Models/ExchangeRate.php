<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single exchange rate: how many units of the BASE currency equal one unit of
 * the TARGET currency (e.g. base=PKR, rate 278.5 => 1 USD = 278.5 PKR).
 *
 * Rates are stored as DECIMAL (18,8), never float, per the financial-precision
 * requirement. A row exists only for a currency the provider actually returned
 * or an admin explicitly saved — a rate is never invented, and a failed refresh
 * never overwrites a valid existing rate.
 */
class ExchangeRate extends Model
{
    protected $table = 'exchange_rates';

    protected $fillable = [
        'currency',
        'base_currency',
        'rate',
        'provider',
        'retrieved_at',
    ];

    protected $casts = [
        'rate' => 'decimal:8',
        'retrieved_at' => 'datetime',
    ];

    /**
     * The base-currency code this rate is expressed against.
     */
    public function baseCurrency(): string
    {
        return (string) ($this->base_currency ?: 'PKR');
    }
}
