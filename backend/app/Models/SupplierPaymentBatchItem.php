<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SupplierPaymentBatchItem extends Model
{
    use HasFactory;

    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'batch_id',
        'supplier_id',
        'transaction_reference',
        'outstanding_before',
        'amount_paid',
        'remaining_after',
        'status',
        'ledger_entry_id',
    ];

    protected $casts = [
        'outstanding_before' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'remaining_after' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(SupplierPaymentBatch::class, 'batch_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierLedgerEntry::class);
    }
}
