<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashRegisterEntry extends Model
{
    protected $fillable = ['cash_register_id', 'user_id', 'type', 'amount', 'reason'];

    protected $casts = ['amount' => 'decimal:2'];

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
