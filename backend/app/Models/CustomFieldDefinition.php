<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user-defined custom field (product / customer / supplier / service_order)
 * for the GENERAL business vertical. Definitions are business-scoped and the
 * values are stored EAV-style in custom_field_values.
 */
class CustomFieldDefinition extends Model
{
    public const APPLIES_TO = ['product', 'customer', 'supplier', 'service_order'];

    public const FIELD_TYPES = ['text', 'number', 'date', 'select', 'boolean', 'multiselect'];

    protected $fillable = [
        'business_type', 'applies_to', 'field_key', 'label', 'field_type',
        'options', 'is_required', 'is_active', 'sort_order', 'created_by',
    ];

    protected $casts = [
        'options' => 'array',
        'is_required' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * The values recorded against this definition.
     */
    public function values(): HasMany
    {
        return $this->hasMany(CustomFieldValue::class, 'definition_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
