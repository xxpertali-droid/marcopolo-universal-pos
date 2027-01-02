<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CateringProductionPlan extends Model
{
    use HasFactory;

    public const STATUSES = ['draft', 'scheduled', 'in_progress', 'completed', 'cancelled'];

    protected $fillable = [
        'catering_event_id', 'business_type', 'production_date', 'status', 'notes', 'created_by',
    ];

    protected $casts = ['production_date' => 'date'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CateringProductionItem::class);
    }
}
