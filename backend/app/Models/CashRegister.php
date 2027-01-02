<?php

namespace App\Models;

use App\Models\Concerns\ScopesToUserBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashRegister extends Model
{
    use ScopesToUserBranch;

    protected $fillable = [
        'user_id', 'branch_id', 'register_id', 'opening_balance', 'cash_in', 'cash_out', 'cash_sales',
        'card_sales', 'mobile_sales', 'expenses', 'expected_balance', 'actual_balance',
        'difference', 'notes', 'opened_at', 'closed_at', 'status',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'cash_in' => 'decimal:2',
        'cash_out' => 'decimal:2',
        'cash_sales' => 'decimal:2',
        'card_sales' => 'decimal:2',
        'mobile_sales' => 'decimal:2',
        'expenses' => 'decimal:2',
        'expected_balance' => 'decimal:2',
        'actual_balance' => 'decimal:2',
        'difference' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The physical register this shift was opened on (null for legacy shifts
     * recorded before the registers feature).
     */
    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class, 'register_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CashRegisterEntry::class);
    }

    /**
     * Cash movements for this shift (domain name for `entries`).
     */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    /**
     * Tender lines settled during this shift.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }
}
