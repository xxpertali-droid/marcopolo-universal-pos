<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The catering equipment fleet — deg, crockery, tents, chairs… each with an
 * on-hand quantity that issues draw down from.
 */
class CateringEquipment extends Model
{
    use HasFactory;

    public const TYPES = ['deg', 'crockery', 'tents', 'chairs', 'other'];

    protected $fillable = ['name', 'type', 'quantity', 'unit', 'notes', 'is_active', 'business_type'];

    protected $casts = [
        'quantity' => 'integer',
        'is_active' => 'boolean',
    ];

    public function issues(): HasMany
    {
        return $this->hasMany(CateringEquipmentIssue::class);
    }
}
