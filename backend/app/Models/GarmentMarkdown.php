<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GarmentMarkdown extends Model
{
    public const SCOPES = ['product', 'category', 'season', 'collection', 'variant', 'clearance'];

    protected $fillable = [
        'business_type', 'name', 'scope', 'product_id', 'category_id',
        'season', 'collection_id', 'variant_id', 'discount_percent',
        'start_date', 'end_date', 'status', 'notes',
    ];

    protected $casts = [
        'discount_percent' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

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
