<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single custom-field value attached to a subject (product / customer /
 * supplier / service_order), stored EAV-style so any subject can carry any set
 * of user-defined fields without a schema change.
 */
class CustomFieldValue extends Model
{
    protected $fillable = [
        'definition_id', 'subject_type', 'subject_id', 'value',
    ];

    public function definition(): BelongsTo
    {
        return $this->belongsTo(CustomFieldDefinition::class, 'definition_id');
    }
}
