<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Per-line dispensing / dosage instruction attached to a prescription.
 * Structured (dosage, frequency, duration, route, timing) so a pharmacist can
 * print or look up the instruction set rather than a free-text note.
 */
class DosageRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'prescription_id', 'product_id', 'medicine_name', 'dosage', 'frequency',
        'duration', 'route', 'timing', 'instructions',
    ];

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
