<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GarmentSizeChart extends Model
{
    protected $fillable = [
        'business_type', 'name', 'category_id', 'collection_id', 'unit', 'rows', 'notes',
    ];

    protected $casts = ['rows' => 'array'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(GarmentCollection::class, 'collection_id');
    }
}
