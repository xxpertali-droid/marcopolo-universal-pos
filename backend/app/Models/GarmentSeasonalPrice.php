<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentSeasonalPrice extends Model
{
    protected $fillable = [
        'business_type', 'name', 'season', 'collection_id',
        'discount_percent', 'start_date', 'end_date', 'status',
    ];

    protected $casts = [
        'discount_percent' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function collection(): BelongsTo
    {
        return $this->belongsTo(GarmentCollection::class, 'collection_id');
    }

    /**
     * Whether the rule is currently in effect (active + within its date window).
     */
    public function isLive(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }
        $today = now()->toDateString();
        if ($this->start_date && $this->start_date->toDateString() > $today) {
            return false;
        }
        if ($this->end_date && $this->end_date->toDateString() < $today) {
            return false;
        }

        return true;
    }
}
