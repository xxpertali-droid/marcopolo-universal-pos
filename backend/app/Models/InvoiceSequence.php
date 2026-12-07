<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single row per invoice-number prefix (e.g. 'POS-'). The row is
 * `lockForUpdate`-locked at allocation time by InvoiceNumberService so
 * concurrent sales are serialized — the sequence can never hand out the same
 * number twice (see database/migrations/..._create_invoice_sequences_table.php).
 */
class InvoiceSequence extends Model
{
    protected $table = 'invoice_sequences';

    // The primary key is the (string) prefix — NOT an auto-incrementing id.
    protected $primaryKey = 'prefix';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['prefix', 'next_value'];

    protected $casts = [
        'next_value' => 'integer',
    ];
}
