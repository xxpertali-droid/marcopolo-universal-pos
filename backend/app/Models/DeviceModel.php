<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Electronics device model (a brand's product line with its specifications).
 *
 * Example: Brand = Samsung, Model = Galaxy S24, specs = {ram: "8GB", storage:
 * "256GB", screen: "6.2 inch"}. Models are shared catalogue data (like brands).
 */
class DeviceModel extends Model
{
    protected $table = 'device_models';

    protected $fillable = [
        'brand_id', 'name', 'model_number', 'category', 'specs', 'release_year', 'is_active',
    ];

    protected $casts = [
        'specs' => 'array',
        'release_year' => 'integer',
        'is_active' => 'boolean',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }
}
