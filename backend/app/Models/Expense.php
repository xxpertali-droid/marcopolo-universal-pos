<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    protected $fillable = [
        'user_id',
        'category',
        'expense_category_id',
        'description',
        'amount',
        'expense_date',
        'reference',
        'business_type',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'expense_date' => 'date',
    ];

    /**
     * Restrict to the active business type (untagged legacy rows still count —
     * see Setting::activeBusinessScope()). Schema-safe: applies no constraint
     * until the additive business_type migration has run.
     */
    public function scopeInActiveBusiness($query)
    {
        return $query->where(\App\Models\Setting::activeBusinessScope());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }
}
