<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hotel corporate account (corporate billing).
 *
 * A company that pays for its guests' stays on account. Reservations linked via
 * `corporate_account_id` become corporate receivables on this account's
 * statement, bounded by `credit_limit` and settled per `payment_terms_days`.
 */
class HotelCorporateAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'contact_person', 'phone', 'email', 'address',
        'credit_limit', 'discount_pct', 'payment_terms_days', 'is_active',
        'notes', 'created_by',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:2',
        'discount_pct' => 'decimal:2',
        'payment_terms_days' => 'integer',
        'is_active' => 'boolean',
    ];

    public function reservations(): HasMany
    {
        return $this->hasMany(HotelReservation::class, 'corporate_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
