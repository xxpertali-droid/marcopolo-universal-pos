<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JournalEntry extends Model
{
    use HasFactory;

    public const STATUS_POSTED = 'posted';
    public const STATUS_VOID = 'void';

    protected $fillable = [
        'date',
        'reference',
        'description',
        'user_id',
        'status',
    ];

    protected $casts = [
        'date' => 'date',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * True when total debits equal total credits (and both are non-zero).
     */
    public function isBalanced(): bool
    {
        $debits = round((float) $this->lines()->sum('debit'), 2);
        $credits = round((float) $this->lines()->sum('credit'), 2);

        return $debits > 0 && $debits === $credits;
    }

    public function total(): float
    {
        return round((float) $this->lines()->sum('debit'), 2);
    }
}
