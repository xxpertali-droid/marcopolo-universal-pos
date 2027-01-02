<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GarmentLookbook extends Model
{
    protected $fillable = [
        'business_type', 'name', 'season', 'collection_id',
        'description', 'cover_image', 'status',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(GarmentLookbookItem::class, 'lookbook_id')->orderBy('sort_order');
    }
}
